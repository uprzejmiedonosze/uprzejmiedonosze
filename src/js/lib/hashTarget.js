/**
 * Element wskazywany przez fragment URL-a (`#id`) albo null.
 * Nie przez querySelector: fragment bywa niepoprawnym selektorem (ID zgłoszenia
 * od cyfry, polskie znaki zakodowane jako %XX).
 * @param {string} hash
 * @returns {HTMLElement|null}
 */
export function hashTarget(hash) {
  try {
    return document.getElementById(decodeURIComponent(hash.slice(1)))
  } catch {
    return null
  }
}
