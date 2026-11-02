import { readFile } from "node:fs/promises";
import { resolve } from "node:path";
import { z } from "zod";
import { Config, scopes, approvalModes } from "./model.js";
const schema = z.strictObject({
  mode: z.enum(["development", "production"]),
  host: z.string().default("127.0.0.1"),
  port: z.number().int().min(1).max(65535).default(3333),
  origin: z.string().url(),
  sites: z
    .array(
      z.strictObject({
        id: z.string().regex(/^[a-z0-9-]+$/),
        name: z.string(),
        url: z.string().url(),
        adapter: z.enum(["local", "wordpress"]),
        dataFile: z.string().optional(),
        usernameEnv: z.string().optional(),
        passwordEnv: z.string().optional(),
        allowLocalDevelopment: z.boolean().optional(),
      }),
    )
    .min(1),
  bindings: z.array(
    z.strictObject({
      subject: z.string(),
      siteId: z.string(),
      scopes: z.array(z.enum(scopes)),
      approvalMode: z.enum(approvalModes).default("ask"),
    }),
  ),
  revokedJtis: z.array(z.string()).default([]),
  devToken: z.string().optional(),
  issuer: z.string().url().optional(),
  audience: z.string().optional(),
  jwksUrl: z.string().url().optional(),
  uiDist: z.string().optional(),
  ownerKeyEnv: z.string().regex(/^[A-Z][A-Z0-9_]*$/).default("MOEVIBE_OWNER_KEY"),
});
export const devConfig = (): Config => ({
  mode: "development",
  host: "127.0.0.1",
  port: 3333,
  origin: "http://127.0.0.1:3333",
  sites: [
    {
      id: "demo",
      name: "MoeVibe Studio",
      url: "http://127.0.0.1:3333",
      adapter: "local",
      dataFile: resolve(process.cwd(), "data/demo.json"),
    },
  ],
  bindings: [{ subject: "dev-user", siteId: "demo", scopes: [...scopes] }],
  revokedJtis: [],
  devToken: "moeart-local-demo-token",
  ownerKeyEnv: "MOEVIBE_OWNER_KEY",
  uiDist: resolve(process.cwd(), "../../examples/react-console/dist"),
});
export async function loadConfig() {
  const config = schema.parse(
    process.env.MOEART_CONFIG
      ? JSON.parse(await readFile(process.env.MOEART_CONFIG, "utf8"))
      : devConfig(),
  );
  if (
    config.mode === "development" &&
    !["127.0.0.1", "::1"].includes(config.host)
  )
    throw new Error("Development mode must bind loopback");
  if (
    config.mode === "production" &&
    (config.devToken ||
      !config.issuer ||
      !config.audience ||
      !config.jwksUrl ||
      new URL(config.origin).protocol !== "https:")
  )
    throw new Error(
      "Production requires HTTPS origin and external issuer, audience, JWKS; no dev token",
    );
  if (new Set(config.sites.map((s) => s.id)).size !== config.sites.length)
    throw new Error("Duplicate site IDs");
  return config;
}
