// Adresy w otwartej wiadomości: nadawca (.gD) i odbiorcy (.g2) mają atrybut `email`.
const SELECTOR = '[role="main"] .gD[email], [role="main"] .g2[email]'
const TTL_MS = 10 * 60 * 1000

const cache = new Map() // adres => { text, at }; tylko w pamięci karty, to dane osobowe
let pending = false
let retryAt = 0 // po błędzie nie pytamy od razu: sama plakietka też zmienia DOM
let timer

// tytuł karty to „Temat - moj@adres - Gmail”; o sobie nie pytamy
const isOwn = email => document.title.toLowerCase().includes(email)

const addresses = () => [...document.querySelectorAll(SELECTOR)]
  .map(element => ({ element, email: element.getAttribute('email').toLowerCase() }))
  .filter(({ email }) => !isOwn(email))

const fresh = email => cache.has(email) && Date.now() - cache.get(email).at < TTL_MS

function badge(element, email, text, href) {
  const next = element.nextElementSibling
  if (next?.classList.contains('ud-contact')) {
    if (next.dataset.email === email && next.textContent === text) return
    next.remove()
  }
  if (!text) return
  const node = document.createElement(href ? 'a' : 'span')
  node.className = 'ud-contact'
  node.dataset.email = email
  node.textContent = text
  if (href) Object.assign(node, { href, target: '_blank', rel: 'noopener' })
  element.after(node)
}

async function refresh() {
  const found = addresses()
  found.filter(({ email }) => fresh(email))
    .forEach(({ element, email }) => badge(element, email, cache.get(email).text))

  const unknown = [...new Set(found.map(({ email }) => email).filter(email => !fresh(email)))].slice(0, 50)
  if (!unknown.length || pending || Date.now() < retryAt) return

  pending = true
  let response
  try {
    response = await chrome.runtime.sendMessage({ emails: unknown })
  } finally {
    pending = false
  }

  if (response?.contacts) {
    unknown.forEach(email => cache.set(email, { text: response.contacts[email] ?? '', at: Date.now() }))
    return schedule()
  }
  // błędu nie zapamiętujemy: po chwili następna zmiana w Gmailu spróbuje ponownie
  retryAt = Date.now() + 30 * 1000
  console.warn('UD kontakty:', response?.error)
  if (response?.error === 'login') {
    const first = found[0]
    badge(first.element, first.email, 'Zaloguj się do UD', 'https://uprzejmiedonosze.net/app/account')
  }
}

function schedule() {
  clearTimeout(timer)
  timer = setTimeout(refresh, 500)
}

// własne plakietki też są zmianą DOM, ale drugi przebieg niczego już nie dopisuje
new MutationObserver(schedule).observe(document.body, { childList: true, subtree: true })
schedule()
