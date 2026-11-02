import { z } from "zod";
export const scopes = ["read", "content:draft", "media:read", "content:trash"] as const;
export const approvalModes = ["ask", "auto", "full"] as const;
export type ApprovalMode = (typeof approvalModes)[number];
export type Scope = (typeof scopes)[number];
export interface Principal {
  subject: string;
  siteId: string;
  scopes: Scope[];
  expiresAt?: number;
  tokenId?: string;
}
export interface Site {
  id: string;
  name: string;
  url: string;
  adapter: "local" | "wordpress";
  dataFile?: string;
  usernameEnv?: string;
  passwordEnv?: string;
  allowLocalDevelopment?: boolean;
}
export interface Binding {
  subject: string;
  siteId: string;
  scopes: Scope[];
  approvalMode?: ApprovalMode;
}
export interface Config {
  mode: "development" | "production";
  host: string;
  port: number;
  origin: string;
  sites: Site[];
  bindings: Binding[];
  revokedJtis: string[];
  devToken?: string;
  issuer?: string;
  audience?: string;
  jwksUrl?: string;
  uiDist?: string;
  ownerKeyEnv?: string;
}
export interface Content {
  id: number;
  type: "post" | "page";
  status: "draft" | "publish" | "trash";
  title: string;
  content: string;
  excerpt: string;
  url: string;
  modified_gmt: string;
  revision?: string;
}
export class BridgeError extends Error {
  constructor(
    public status: number,
    public code: string,
    message: string,
  ) {
    super(message);
  }
}
export const idSchema = z.coerce.number().int().positive();
export const listSchema = z.strictObject({
  type: z.enum(["post", "page"]).default("post"),
  status: z.enum(["draft", "publish"]).optional(),
  page: z.coerce.number().int().min(1).max(10000).default(1),
  per_page: z.coerce.number().int().min(1).max(100).default(20),
});
export const draftSchema = z.strictObject({
  type: z.enum(["post", "page"]),
  title: z.string().trim().min(1).max(300),
  content: z.string().max(100000),
  excerpt: z.string().max(2000).optional(),
});
export const patchSchema = z
  .strictObject({
    title: z.string().trim().min(1).max(300).optional(),
    content: z.string().max(100000).optional(),
    excerpt: z.string().max(2000).optional(),
  })
  .refine(
    (v) => Object.keys(v).length > 0,
    "At least one editable field is required",
  );
export type ListInput = z.infer<typeof listSchema>;
export type DraftInput = z.infer<typeof draftSchema>;
export type PatchInput = z.infer<typeof patchSchema>;
export interface Adapter {
  siteInfo(): Promise<unknown>;
  list(input: ListInput): Promise<unknown>;
  get(id: number): Promise<Content>;
  create(input: DraftInput): Promise<Content>;
  update(id: number, input: PatchInput, expectedRevision?: string): Promise<Content>;
  trash(id: number, expectedRevision: string): Promise<{ id: number; status: "trash"; recoverable: true }>;
  media(): Promise<unknown>;
}
export function requireScope(p: Principal, s: Scope) {
  if (!p.scopes.includes(s))
    throw new BridgeError(403, "insufficient_scope", `Required scope: ${s}`);
}
