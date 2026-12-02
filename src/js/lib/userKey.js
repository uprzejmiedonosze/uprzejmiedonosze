import { getFirebaseConfig } from './firebaseConfig'

// W1: klucz użytkownika K_u z Firestore (udKeys/{uid}, reguły w src/firestore.rules). Serwer dostaje go przy
// logowaniu (nagłówek X-UD-Key do /api/verify-token) i trzyma tylko w ciasteczku przeglądarki – sam go nie ma.
// Firestore przez REST: bez SDK w paczce, ten sam kontrakt co appka mobilna (src/api/userKey.ts w -pro).

const isEmulator = () => ['localhost', '127.0.0.1'].includes(document.location.hostname)

const b64url = (bytes) => btoa(String.fromCharCode(...bytes)).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '')

/** K_u (base64url, 32 B) albo null na emulatorze (dev: serwer używa klucza deweloperskiego). Tworzy klucz raz. */
export async function getUserKey(user) {
  if (isEmulator()) return null
  const idToken = await user.getIdToken()
  const { projectId } = getFirebaseConfig()
  const base = `https://firestore.googleapis.com/v1/projects/${projectId}/databases/(default)/documents/udKeys`
  const headers = { Authorization: `Bearer ${idToken}` }
  const read = async () => {
    const res = await fetch(`${base}/${encodeURIComponent(user.uid)}`, { headers })
    if (res.ok) return (await res.json())?.fields?.k?.stringValue ?? null
    if (res.status === 404) return null
    throw new Error(`Firestore: HTTP ${res.status}`)
  }

  const existing = await read()
  if (existing) return existing

  const key = b64url(crypto.getRandomValues(new Uint8Array(32)))
  const res = await fetch(`${base}?documentId=${encodeURIComponent(user.uid)}`, {
    method: 'POST',
    headers: { ...headers, 'Content-Type': 'application/json' },
    body: JSON.stringify({ fields: { k: { stringValue: key } } }),
  })
  if (res.ok) return key
  // równoległe logowanie (inna karta, appka) utworzyło klucz pierwsze – bierzemy tamten
  const created = await read()
  if (created) return created
  throw new Error(`Firestore: HTTP ${res.status}`)
}
