# Zgłaszanie błędów bezpieczeństwa

Podatności zgłaszaj prywatnie: [Security → Report a vulnerability](https://github.com/uprzejmiedonosze/uprzejmiedonosze/security/advisories/new).
Nie opisuj ich w publicznych issues.

## Co zgłaszać gdzie

- **Prywatne zgłoszenie:** błąd, który da się wykorzystać – opisz, co zyskuje atakujący i jak to odtworzyć.
- **Zwykłe [issue](https://github.com/uprzejmiedonosze/uprzejmiedonosze/issues):** propozycje utwardzeń bez pokazanego
  scenariusza ataku (nagłówki HTTP, wersje w odpowiedziach, dobre praktyki).

## Testowanie

Testuj na lokalnej instancji (`make dev`). Nie testuj na produkcji ani na stagingu bez wcześniejszej zgody.

## Bug bounty

Program bug bounty dotyczy wyłącznie złamania szyfrowania danych w bazie. Zasady są opisane na stronie
[uprzejmiedonosze.net/bezpieczenstwo.html](https://uprzejmiedonosze.net/bezpieczenstwo.html).
Pozostałe zgłoszenia nie są nagradzane.
