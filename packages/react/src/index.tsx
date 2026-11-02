import { createContext, useContext, useEffect, useMemo, useState, type ReactNode } from 'react';
import { createSiteBridgeClient, type Session, type SiteBridgeClient } from './client.js';
export * from './client.js';
interface BridgeContext { client: SiteBridgeClient; session: Session | null; setSession: (session: Session | null) => void; loading: boolean; error: string | null }
const Context = createContext<BridgeContext | null>(null);
export function SiteBridgeProvider({ children, basePath = '/api' }: { children: ReactNode; basePath?: string }) {
  const [session, setSession] = useState<Session | null>(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);
  const client = useMemo(() => createSiteBridgeClient({ basePath, onUnauthorized: () => setSession({ authenticated: false }) }), [basePath]);
  useEffect(() => {
    const controller = new AbortController();
    setLoading(true); setSession(null); setError(null);
    client.session(controller.signal).then(value => { if (!controller.signal.aborted) setSession(value); }).catch(error => { if (!controller.signal.aborted) setError(error.message); }).finally(() => { if (!controller.signal.aborted) setLoading(false); });
    return () => controller.abort();
  }, [client]);
  return <Context.Provider value={{ client, session, setSession, loading, error }}>{children}</Context.Provider>;
}
export function useSiteBridge() { const value = useContext(Context); if (!value) throw new Error('useSiteBridge requires SiteBridgeProvider'); return value; }
