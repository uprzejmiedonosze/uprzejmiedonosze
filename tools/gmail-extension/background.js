// Zapytanie idzie z service workera: z content scriptu obowiązywałby CORS strony Gmaila.
// Dzięki host_permissions przeglądarka dołącza ciasteczko sesji UD.
const URL = 'https://uprzejmiedonosze.net/api/admin/contacts'

async function contacts(emails) {
  const response = await fetch(URL, {
    method: 'POST',
    credentials: 'include',
    redirect: 'manual',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({ emails })
  })
  // 401: brak klucza danych, 403: brak sesji albo konto bez uprawnień
  if (response.type === 'opaqueredirect' || response.status === 401 || response.status === 403)
    return { error: 'login' }
  if (!response.ok) return { error: `HTTP ${response.status}` }
  return response.json()
}

chrome.runtime.onMessage.addListener((message, sender, sendResponse) => {
  contacts(message.emails).then(sendResponse, error => sendResponse({ error: error.message }))
  return true // odpowiedź asynchroniczna
})
