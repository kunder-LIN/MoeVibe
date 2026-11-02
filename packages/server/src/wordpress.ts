import https from "node:https";
import http from "node:http";
import { lookup } from "node:dns/promises";
import ipaddr from "ipaddr.js";
import {
  Adapter,
  BridgeError,
  Content,
  Site,
  ListInput,
  DraftInput,
  PatchInput,
} from "./model.js";
export function isPublicAddress(address: string) {
  try {
    const parsed = ipaddr.process(address);
    return parsed.range() === "unicast";
  } catch {
    return false;
  }
}
export async function safeJson(
  url: URL,
  options: {
    method?: string;
    body?: unknown;
    authorization?: string;
    allowLocal?: boolean;
    expectedRevision?: string;
  } = {},
) {
  if (url.username || url.password || url.hash)
    throw new BridgeError(400, "unsafe_target", "Unsafe upstream URL");
  const host = url.hostname.replace(/^\[|\]$/g, "");
  const local =
    options.allowLocal === true &&
    ["localhost", "127.0.0.1", "::1"].includes(host);
  if (url.protocol !== "https:" && !(local && url.protocol === "http:"))
    throw new BridgeError(400, "unsafe_target", "Upstream must use HTTPS");
  const addresses = await lookup(host, { all: true });
  if (
    !addresses.length ||
    (!local && addresses.some((x) => !isPublicAddress(x.address))) ||
    (local && addresses.some((x) => !["127.0.0.1", "::1"].includes(x.address)))
  )
    throw new BridgeError(
      400,
      "unsafe_target",
      "Private or non-public upstream is blocked",
    );
  const chosen = addresses[0];
  const body =
    options.body === undefined ? undefined : JSON.stringify(options.body);
  return new Promise<any>((resolve, reject) => {
    const request = (url.protocol === "https:" ? https : http).request(
      url,
      {
        method: options.method ?? "GET",
        lookup: ((_hostname: any, opts: any, cb: any) =>
          opts.all
            ? cb(null, [chosen])
            : cb(null, chosen.address, chosen.family)) as any,
        headers: {
          Accept: "application/json",
          ...(options.expectedRevision ? { "If-Match": `"${options.expectedRevision}"` } : {}),
          ...(options.authorization
            ? { Authorization: options.authorization }
            : {}),
          ...(body
            ? {
                "Content-Type": "application/json",
                "Content-Length": Buffer.byteLength(body),
              }
            : {}),
        },
        timeout: 10000,
      },
      (response) => {
        const status = response.statusCode ?? 502;
        if (status >= 300 && status < 400) {
          response.resume();
          reject(
            new BridgeError(
              502,
              "redirect_blocked",
              "Upstream redirects are not allowed",
            ),
          );
          return;
        }
        let size = 0;
        const chunks: Buffer[] = [];
        response.on("data", (chunk) => {
          size += chunk.length;
          if (size > 2_000_000) {
            response.destroy();
            reject(
              new BridgeError(
                502,
                "upstream_too_large",
                "Upstream response exceeded limit",
              ),
            );
          } else chunks.push(chunk);
        });
        response.on("error", () =>
          reject(
            new BridgeError(
              502,
              "upstream_error",
              "Upstream connection failed",
            ),
          ),
        );
        response.on("end", () => {
          if (status < 200 || status >= 300) {
            reject(
              new BridgeError(
                status === 404 ? 404 : status === 412 ? 409 : 502,
                status === 412 ? "content_changed" : "upstream_error",
                status === 412 ? "Content changed after review; request a new approval" : "Upstream request failed",
              ),
            );
            return;
          }
          try {
            resolve(JSON.parse(Buffer.concat(chunks).toString("utf8")));
          } catch {
            reject(
              new BridgeError(502, "invalid_upstream", "Invalid upstream JSON"),
            );
          }
        });
      },
    );
    request.on("timeout", () => request.destroy());
    request.on("error", () =>
      reject(
        new BridgeError(502, "upstream_error", "Upstream connection failed"),
      ),
    );
    if (body) request.write(body);
    request.end();
  });
}
export class WordPressAdapter implements Adapter {
  constructor(
    private site: Site,
    private mode: string,
  ) {}
  private async call(path: string, method = "GET", body?: unknown, expectedRevision?: string) {
    const username = process.env[this.site.usernameEnv ?? ""];
    const password = process.env[this.site.passwordEnv ?? ""];
    if (!username || !password)
      throw new BridgeError(
        503,
        "upstream_not_configured",
        "WordPress credentials are not configured on the server",
      );
    const base = new URL(this.site.url);
    const [pathname, search] = path.split("?");
    base.pathname =
      base.pathname.replace(/\/$/, "") + "/wp-json/moeart/v1" + pathname;
    base.search = search ?? "";
    return safeJson(base, {
      method,
      body,
      expectedRevision,
      authorization: `Basic ${Buffer.from(`${username}:${password}`).toString("base64")}`,
      allowLocal:
        this.mode === "development" && this.site.allowLocalDevelopment,
    });
  }
  async siteInfo() {
    return { ...(await this.call("/site")), id: this.site.id };
  }
  list(input: ListInput) {
    const q = new URLSearchParams(
      Object.entries(input)
        .filter(([, v]) => v !== undefined)
        .map(([k, v]) => [k, String(v)]),
    );
    return this.call(`/content?${q}`);
  }
  get(id: number): Promise<Content> {
    return this.call(`/content/${id}`);
  }
  create(input: DraftInput): Promise<Content> {
    return this.call("/drafts", "POST", input);
  }
  async update(id: number, input: PatchInput, expectedRevision?: string): Promise<Content> {
    return this.call(`/drafts/${id}`, "PATCH", input, expectedRevision);
  }
  async trash(id: number, expectedRevision: string): Promise<{ id: number; status: "trash"; recoverable: true }> {
    return this.call(`/drafts/${id}/trash`, "POST", {}, expectedRevision);
  }
  async media() {
    const result = await this.call("/media");
    return { ...result, items: result.items.map((item: any) => ({ ...item, mimeType: item.mime_type ?? item.mimeType })) };
  }
}
