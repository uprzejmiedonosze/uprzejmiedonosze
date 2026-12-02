import Api from '../lib/Api'
import { message, error } from '../lib/toast'

// W1: „Zaszyfruj teraz” na /app/account – przepisuje dane konta na klucz z Firestore (POST /api/key/migrate).
document.addEventListener('DOMContentLoaded', () => {
  const section = document.getElementById('key-section')
  const button = section?.querySelector('#key-migrate')
  if (!button) return

  button.addEventListener('click', async () => {
    button.disabled = true
    try {
      const result = await new Api('/api/key/migrate').post({})
      if (result.status === 'migrated') {
        section.querySelector('p')?.replaceChildren('Twoje dane są zaszyfrowane kluczem z Twojego konta.')
        button.remove()
        message('Dane zaszyfrowane.')
      } else {
        button.disabled = false
        error('Części danych nie udało się zaszyfrować – spróbujemy ponownie w nocy.')
      }
    } catch (e) {
      button.disabled = false
      error(e?.message ?? 'Nie udało się zaszyfrować danych.')
    }
  })
})
