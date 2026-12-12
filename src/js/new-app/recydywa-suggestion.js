import { warning } from '../lib/toast'

/** „Dodać do komentarza” w ramce recydywy pod zdjęciem. */

/** Tekst dodany do komentarza i numer rejestracyjny, którego dotyczy. */
let added = null
/** Ostatnia odpowiedź o recydywie, żeby „Cofnij” nie pytało serwera. */
let last = null
let shownFor = null

export const cleanPlate = plateId => (plateId || '').replace(/\s+/g, '').toUpperCase().slice(0, 8)
const box = () => /** @type {HTMLElement} */ (document.querySelector('.recydywa-suggestion'))
const commentField = () => /** @type {HTMLTextAreaElement} */ (document.getElementById('comment'))
const plateValue = () => cleanPlate(/** @type {HTMLInputElement} */ (document.getElementById('plateId'))?.value)

function track(action) {
    _paq.push(['trackEvent', 'Recydywa', action])
}

function setComment(value) {
    const comment = commentField()
    comment.value = value
    comment.dispatchEvent(new Event('input', { bubbles: true }))
    comment.dispatchEvent(new Event('change', { bubbles: true }))
}

/** false, gdy autor zdążył zmienić dodany tekst i nie da się go wyciąć. */
function removeAdded() {
    if (!added) return true
    const value = commentField().value
    const found = value.includes(added.text)
    if (found) setComment(value.replace(added.text, '').trim())
    added = null
    return found
}

function showState(state) {
    box().hidden = state === 'hidden'
    box().classList.toggle('added', state === 'added')
    // z sugestią ramka nie pokazuje przykładowego zgłoszenia ani objaśnienia
    box().closest('.recydywa-details')?.classList.toggle('has-suggestion', state !== 'hidden')
}

export function hideSuggestion() {
    if (box()) showState('hidden')
}

/** @param {{plateId: string, suggestion?: {key: string, text: string}[]} | null} recydywa */
export function renderSuggestion(recydywa) {
    if (!box()) return
    const plateId = plateValue()
    // odpowiedź dla innego numeru niż w formularzu: nie wolno pokazać historii cudzego pojazdu
    if (recydywa && recydywa.plateId !== plateId) return
    last = recydywa

    if (added && added.plateId !== plateId && !removeAdded())
        warning('Numer rejestracyjny się zmienił – usuń z komentarza opis recydywy poprzedniego pojazdu')
    if (added) return showState('added')

    const comment = commentField().value
    const text = (recydywa?.suggestion || [])
        .map(sentence => sentence.text)
        .filter(sentence => !comment.includes(sentence))
        .join(' ')
    if (!text) return showState('hidden')

    box().querySelector('.recydywa-suggestion-text').textContent = text
    showState('offer')
    if (shownFor !== plateId) track('suggestion-shown')
    shownFor = plateId
}

export function initSuggestion() {
    if (!box()) return

    box().querySelector('.js-suggestion-add').addEventListener('click', () => {
        const text = box().querySelector('.recydywa-suggestion-text').textContent
        if (!text) return
        const comment = commentField().value.trim()
        const separator = comment === '' ? '' : /[.!?]$/.test(comment) ? ' ' : '. '
        setComment(comment + separator + text)
        added = { plateId: plateValue(), text }
        showState('added')
        track('suggestion-added')
    })

    box().querySelector('.js-suggestion-undo').addEventListener('click', () => {
        removeAdded()
        renderSuggestion(last)
        track('suggestion-undone')
    })
}
