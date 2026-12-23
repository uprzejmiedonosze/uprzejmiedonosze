# Rozszerzenie Gmaila: kontakty z Uprzejmie Donoszę i Patronite

Obok nadawcy i odbiorców otwartej wiadomości pokazuje np.
„Patron 25 zł, łącznie 750 zł. W UD od 2023, 273 zgłoszenia”.

## Instalacja (Chrome)

1. `chrome://extensions` → włącz „Tryb dewelopera”.
2. „Załaduj rozpakowane” → wskaż ten katalog (`tools/gmail-extension`).
3. Zaloguj się na https://uprzejmiedonosze.net kontem admina (`User::isAdmin()`), odśwież Gmaila.

## Jak to działa

`POST /api/admin/contacts` (`src/inc/store/Contact.php`), autoryzacja sesją admina — w rozszerzeniu nie ma żadnych
tokenów. Gdy sesja wygaśnie, zamiast danych pojawia się link „Zaloguj się do UD”.

- „ok.” przy sumie: Patronite dla zakończonych subskrypcji podaje tylko liczbę obciążeń, więc to próg × liczba.
- Były patron, który zmieniał próg, jest pokazany z najwyższym progiem, niekoniecznie ostatnim.
- Konto w UD na inny adres niż w Patronite zostanie znalezione, jeśli ten adres jest w notatce patrona.
- Liczba zgłoszeń to `appsCount` użytkownika.
- Subskrypcje z aplikacji iOS nie są uwzględniane.
