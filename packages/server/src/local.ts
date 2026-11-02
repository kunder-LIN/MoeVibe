import { mkdir, readFile, open, rename } from "node:fs/promises";
import { dirname } from "node:path";
import { randomUUID, createHash } from "node:crypto";
import {
  Adapter,
  BridgeError,
  Content,
  Site,
  ListInput,
  DraftInput,
  PatchInput,
} from "./model.js";
export class LocalAdapter implements Adapter {
  private queue: Promise<unknown> = Promise.resolve();
  constructor(private site: Site) {
    if (!site.dataFile) throw new Error("Local adapter requires dataFile");
  }
  async siteInfo() {
    return {
      id: this.site.id,
      name: this.site.name,
      url: this.site.url,
      adapter: "local",
      capabilities: ["read", "content:draft", "media:read", "content:trash"],
    };
  }
  private version(item: Content): Content {
    const { revision: _, ...value } = item;
    return { ...value, revision: createHash("sha256").update(JSON.stringify(value)).digest("hex") };
  }
  private checkRevision(item: Content, expected?: string) {
    if (expected && this.version(item).revision !== expected)
      throw new BridgeError(409, "content_changed", "Content changed after review; request a new approval");
  }
  private async read(): Promise<Content[]> {
    try {
      return JSON.parse(await readFile(this.site.dataFile!, "utf8"));
    } catch (e: any) {
      if (e.code === "ENOENT")
        return [
          {
            id: 1,
            type: "page",
            status: "publish",
            title: "Welcome to MoeVibe",
            content:
              "Your reference site is connected. Published content is read-only through this bridge.",
            excerpt: "A safe place to explore your site.",
            url: this.site.url,
            modified_gmt: "2026-01-01T00:00:00Z",
          },
        ];
      throw e;
    }
  }
  private write<T>(fn: (items: Content[]) => T): Promise<T> {
    const run = this.queue.then(async () => {
      const items = await this.read();
      const result = fn(items);
      const file = this.site.dataFile!;
      await mkdir(dirname(file), { recursive: true });
      const temp = `${file}.${randomUUID()}.tmp`;
      const handle = await open(temp, "wx", 0o600);
      try {
        await handle.writeFile(JSON.stringify(items, null, 2));
        await handle.sync();
      } finally {
        await handle.close();
      }
      await rename(temp, file);
      // Windows does not support fsync on a directory. The file was already
      // flushed and atomically renamed; do not misreport a committed write.
      if (process.platform !== "win32") {
        const dir = await open(dirname(file), "r");
        try { await dir.sync(); } finally { await dir.close(); }
      }
      return result;
    });
    this.queue = run.catch(() => {});
    return run;
  }
  async list(input: ListInput) {
    const items = (await this.read()).filter(
      (x) =>
        x.type === input.type && x.status !== "trash" && (!input.status || x.status === input.status),
    );
    return {
      items: items.slice(
        (input.page - 1) * input.per_page,
        input.page * input.per_page,
      ).map((x) => this.version(x)),
      total: items.length,
      page: input.page,
      per_page: input.per_page,
    };
  }
  async get(id: number) {
    const item = (await this.read()).find((x) => x.id === id && x.status !== "trash");
    if (!item) throw new BridgeError(404, "not_found", "Content was not found");
    return this.version(item);
  }
  async create(input: DraftInput) {
    return this.write((items) => {
      const id = Math.max(0, ...items.map((x) => x.id)) + 1;
      const item: Content = {
        ...input,
        excerpt: input.excerpt ?? "",
        id,
        status: "draft",
        url: `${this.site.url}/?p=${id}`,
        modified_gmt: new Date().toISOString(),
      };
      items.push(item);
      return this.version(item);
    });
  }
  async update(id: number, input: PatchInput, expectedRevision?: string) {
    return this.write((items) => {
      const item = items.find((x) => x.id === id);
      if (!item)
        throw new BridgeError(404, "not_found", "Content was not found");
      if (item.status !== "draft")
        throw new BridgeError(
          409,
          "draft_only",
          "Only draft content can be updated",
        );
      this.checkRevision(item, expectedRevision);
      Object.assign(item, input, { modified_gmt: new Date().toISOString() });
      return this.version(item);
    });
  }
  async trash(id: number, expectedRevision: string) {
    return this.write((items) => {
      const item = items.find((x) => x.id === id);
      if (!item || item.status !== "draft")
        throw new BridgeError(409, "draft_only", "Only existing drafts can be moved to trash");
      this.checkRevision(item, expectedRevision);
      item.status = "trash";
      item.modified_gmt = new Date().toISOString();
      return { id, status: "trash" as const, recoverable: true as const };
    });
  }
  async media() {
    return { items: [], total: 0, page: 1, per_page: 20 };
  }
}
