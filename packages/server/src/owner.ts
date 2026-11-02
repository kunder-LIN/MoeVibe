import type { Express, Request, Response, NextFunction } from "express";
import { createHash, randomBytes } from "node:crypto";
import { z } from "zod";
import { Approvals } from "./approvals.js";
import { Config, BridgeError, approvalModes } from "./model.js";
import { equal, isLoopback } from "./auth.js";

// This local owner credential is separate from every MCP/bearer/demo identity.
// Production needs an authenticated owner identity provider, not this development login.
export function mountOwner(app: Express, config: Config, approvals: Approvals, origins: Set<string>) {
  const sessions = new Map<string, { csrf: string; expires: number; keyHash: string }>();
  const attempts = new Map<string, { count: number; until: number }>();
  const key = () => process.env[config.ownerKeyEnv ?? "MOEVIBE_OWNER_KEY"] ?? "";
  const keyHash = () => createHash("sha256").update(key()).digest("hex");
  const cookie = (req: Request) => req.headers.cookie?.split(";").map((v) => v.trim()).find((v) => v.startsWith("moevibe_owner="))?.slice(14);
  const session = (req: Request) => {
    const id = cookie(req), s = id ? sessions.get(id) : undefined;
    if (!s) return;
    if (s.expires <= Date.now() || s.keyHash !== keyHash()) { sessions.delete(id!); return; }
    return s;
  };
  const origin = (req: Request) => {
    if (!req.headers.origin || !origins.has(req.headers.origin) || req.headers["sec-fetch-site"] === "cross-site")
      throw new BridgeError(403, "invalid_origin", "Same-origin owner request required");
  };
  app.use("/api/owner", (req, _res, next) => {
    if (config.mode !== "development" || !isLoopback(req.socket.remoteAddress))
      return next(new BridgeError(403, "owner_login_unavailable", "Owner login is available only in local development"));
    next();
  });
  app.get("/api/owner/session", (req, res) => {
    const s = session(req);
    res.json({ authenticated: !!s, configured: key().length >= 32, ...(s ? { csrfToken: s.csrf } : {}) });
  });
  app.post("/api/owner/session", (req, res) => {
    origin(req);
    const input = z.strictObject({ key: z.string().min(1).max(1024) }).parse(req.body);
    const ip = req.socket.remoteAddress!;
    const now = Date.now();
    for (const [id, s] of sessions) if (s.expires <= now) sessions.delete(id);
    for (const [id, a] of attempts) if (a.until <= now) attempts.delete(id);
    const a = attempts.get(ip) ?? { count: 0, until: now + 60000 };
    if (++a.count > 5) throw new BridgeError(429, "owner_rate_limited", "Too many owner login attempts; wait one minute");
    attempts.set(ip, a);
    if (key().length < 32 || !equal(key(), input.key)) throw new BridgeError(401, "owner_unauthorized", "Owner key is unavailable or incorrect");
    if (sessions.size >= 100) throw new BridgeError(429, "session_limit", "Too many owner sessions");
    const previous = cookie(req); if (previous) sessions.delete(previous);
    const id = randomBytes(32).toString("hex"), csrfToken = randomBytes(32).toString("hex");
    sessions.set(id, { csrf: csrfToken, expires: now + 1800000, keyHash: keyHash() });
    res.cookie("moevibe_owner", id, { httpOnly: true, sameSite: "strict", secure: false, path: "/api/owner", maxAge: 1800000 });
    res.json({ authenticated: true, configured: true, csrfToken });
  });
  const requireOwner = (req: Request, res: Response, next: NextFunction) => {
    const s = session(req);
    if (!s) return next(new BridgeError(401, "owner_required", "An independent owner session is required"));
    res.locals.owner = s;
    next();
  };
  const csrf = (req: Request, res: Response, next: NextFunction) => {
    try {
      origin(req);
      const value = req.header("X-CSRF-Token");
      if (!value || !equal(value, res.locals.owner.csrf)) throw new BridgeError(403, "invalid_csrf", "Owner CSRF token is required");
      next();
    } catch (e) { next(e); }
  };
  app.delete("/api/owner/session", requireOwner, csrf, (req, res) => {
    sessions.delete(cookie(req)!);
    res.clearCookie("moevibe_owner", { path: "/api/owner", httpOnly: true, sameSite: "strict" });
    res.json({ authenticated: false, configured: key().length >= 32 });
  });
  app.get("/api/owner/policies", requireOwner, (_req, res) => res.json({ items: approvals.policies() }));
  app.patch("/api/owner/policies", requireOwner, csrf, (req, res) => {
    const input = z.strictObject({ subject: z.string().min(1), siteId: z.string().min(1), mode: z.enum(approvalModes) }).parse(req.body);
    res.json({ items: approvals.setMode(input.subject, input.siteId, input.mode) });
  });
  app.get("/api/owner/operations", requireOwner, (_req, res) => res.json({ items: approvals.list() }));
  app.get("/api/owner/operations/:id", requireOwner, (req, res) => res.json(approvals.get(z.uuid().parse(req.params.id), undefined, true)));
  app.post("/api/owner/operations/:id/decision", requireOwner, csrf, async (req, res) => {
    const { decision, fingerprint } = z.strictObject({ decision: z.enum(["approve", "deny"]), fingerprint: z.string().regex(/^[a-f0-9]{64}$/) }).parse(req.body);
    res.json(await approvals.decide(z.uuid().parse(req.params.id), decision, fingerprint));
  });
}
