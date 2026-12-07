// Passkeys im Browser: Optionen vom Server (base64url) umwandeln und die Antwort als JSON zurückgeben
const dec = (s: string) => { const b = atob(s.replace(/-/g, '+').replace(/_/g, '/') + '==='.slice((s.length + 3) % 4)); return Uint8Array.from(b, (c) => c.charCodeAt(0)).buffer }
const enc = (b: ArrayBuffer | null) => (b ? btoa(String.fromCharCode(...new Uint8Array(b))).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '') : null)
const ids = (list?: any[]) => (list ?? []).map((c) => ({ ...c, id: dec(c.id) }))

export const passkeysSupported = () => typeof window.PublicKeyCredential !== 'undefined' && !!navigator.credentials

export async function createPasskey(o: any): Promise<unknown> {
  const c = (await navigator.credentials.create({ publicKey: { ...o, challenge: dec(o.challenge), user: { ...o.user, id: dec(o.user.id) }, excludeCredentials: ids(o.excludeCredentials) } })) as PublicKeyCredential
  const r = c.response as AuthenticatorAttestationResponse
  return { id: c.id, rawId: enc(c.rawId), type: c.type, response: { clientDataJSON: enc(r.clientDataJSON), attestationObject: enc(r.attestationObject), transports: r.getTransports?.() ?? [] } }
}

export async function getPasskey(o: any): Promise<unknown> {
  const c = (await navigator.credentials.get({ publicKey: { ...o, challenge: dec(o.challenge), allowCredentials: ids(o.allowCredentials) } })) as PublicKeyCredential
  const r = c.response as AuthenticatorAssertionResponse
  return { id: c.id, rawId: enc(c.rawId), type: c.type, response: { clientDataJSON: enc(r.clientDataJSON), authenticatorData: enc(r.authenticatorData), signature: enc(r.signature), userHandle: enc(r.userHandle) } }
}
