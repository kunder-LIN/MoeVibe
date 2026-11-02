import { createLocalJWKSet, jwtVerify, type JSONWebKeySet } from "jose";
import { timingSafeEqual } from "node:crypto";
import { BridgeError, Config, Principal, scopes } from "./model.js";
import { safeJson } from "./wordpress.js";
export const isLoopback = (ip: string | undefined) =>
  !!ip && ["127.0.0.1", "::1", "::ffff:127.0.0.1"].includes(ip);
export const equal = (a: string, b: string) =>
  Buffer.byteLength(a) === Buffer.byteLength(b) &&
  timingSafeEqual(Buffer.from(a), Buffer.from(b));
export function resolvePrincipal(
  config: Config,
  subject: string,
  tokenScopes: string[],
  jti?: string,
): Principal {
  if (jti && config.revokedJtis.includes(jti))
    throw new BridgeError(401, "revoked_token", "Token has been revoked");
  const bindings = config.bindings.filter((x) => x.subject === subject);
  if (bindings.length !== 1)
    throw new BridgeError(
      403,
      "site_binding_required",
      "Subject requires exactly one configured site binding",
    );
  const binding = bindings[0];
  if (!config.sites.some((x) => x.id === binding.siteId))
    throw new BridgeError(
      403,
      "site_binding_required",
      "Site binding is unavailable",
    );
  return {
    subject,
    siteId: binding.siteId,
    scopes: binding.scopes.filter((s) => tokenScopes.includes(s)),
  };
}
export function makeAuthenticator(
  config: Config,
  fetchJwks: (url: URL) => Promise<JSONWebKeySet> = safeJson,
) {
  let jwks: ReturnType<typeof createLocalJWKSet> | undefined;
  let fetched = 0;
  return async (
    token: string | undefined,
    remoteIp?: string,
  ): Promise<Principal> => {
    if (!token)
      throw new BridgeError(
        401,
        "unauthorized",
        "Bearer authentication is required",
      );
    if (
      config.mode === "development" &&
      isLoopback(remoteIp) &&
      config.devToken &&
      equal(token, config.devToken)
    )
      return resolvePrincipal(config, "dev-user", [...scopes]);
    if (!config.issuer || !config.audience || !config.jwksUrl)
      throw new BridgeError(401, "unauthorized", "Invalid bearer token");
    try {
      if (!jwks || Date.now() - fetched > 300000) {
        jwks = createLocalJWKSet(await fetchJwks(new URL(config.jwksUrl)));
        fetched = Date.now();
      }
      const { payload } = await jwtVerify(token, jwks, {
        issuer: config.issuer,
        audience: config.audience,
        algorithms: ["RS256", "ES256"],
        requiredClaims: ["sub", "exp", "iat", "jti"],
        maxTokenAge: "1h",
        clockTolerance: 5,
      });
      return { ...resolvePrincipal(
        config,
        payload.sub!,
        typeof payload.scope === "string" ? payload.scope.split(" ") : [],
        payload.jti,
      ), expiresAt: payload.exp! * 1000, tokenId: payload.jti };
    } catch (error) {
      if (error instanceof BridgeError) throw error;
      throw new BridgeError(
        401,
        "unauthorized",
        "Invalid or expired bearer token",
      );
    }
  };
}
