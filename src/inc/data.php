<?php 
declare(strict_types=1);
namespace generator;

$TOPICS = [
    "1" => [
        "title" => "Zachęta finansowa do patoparkowania",
        "ext" => "Legalne parkowanie w strefie płatnego parkowania jest droższe, niż patoparkowanie",
        "desc" => <<<EOD
Aktualna wykładnia przepisów o strefach płatnego parkowania powoduje zachętę ekonomiczną do łamania przepisów. Sytuacja, w której parkowanie nielegalne jest tańsze niż legalne:

   - jest niesprawiedliwa wobec uczciwie parkujących kierowców,
   - skutkuje niszczeniem infrastruktury i zieleni,
   - wymusza na samorządach kreowanie polityki parkingowej za pomocą słupków,
   - generuje olbrzymią presję na straże miejskie,
   - wymusza konieczność patrolowania tego samego terenu przez dwie niezależne służby (kontrolerów strefy płatnego parkowania oraz strażników miejskich).

Dlaczego kwota mandatu nie rośnie z czasem? Ponieważ karana jest czynność zatrzymania, a nie sam postój. Oznacza to, że np. tygodniowy postój na zakazie parkowania nadal grozi grzywną w wysokości 100 zł.

Warto zaznaczyć, że dotlikwa opłata dodatkowa w strefie płatnego parkowania zostanie z całą pewnością nałożona na właściciela auta. Natomiast szanse na mandat dla sprawcy wykroczenia są iluzoryczne.

Należy zauważyć, że zgodnie z art. 13 ustawy o drogach publicznych, w razie nieuiszczenia opłaty za parkowanie w strefie płatnego parkowania, obowiązek zapłaty opłaty dodatkowej co do zasady obciąża właściciela pojazdu. Natomiast obowiązujący w przypadku łamania przepisów o ruchu drogowym kodeks postępowania w sprawach o wykroczenia, wymaga ustalenia sprawcy wykroczenia. Proces ustalania sprawcy istotnie wydłuża procedurę mandatową oraz daje wiele możliwości uchylenia się od przyjęcia mandatu, np. poprzez nieodebranie listu poleconego (kpw. nie zawiera tzw. „fikcji doręczenia”) lub wskazanie obcokrajowca. W obu wypadkach procedura jest umarzana.

Strefy Płatnego Parkowania w Polsce zaczęły powstawać w 1994 roku na bazie rozporządzenia rady ministrów. Już wtedy definiowało możliwość pobierania opłaty w strefie za „parkowanie pojazdów w wyznaczonym miejscu”. Treść tego rozporządzenia została w 2003 roku przeniesiona do ustawy o drogach publicznych. Przez następne 20 lat gminy pobierały opłaty w całym obszarze strefy, a wojewódzkie sądy administracyjne twierdziły, że „jeżeli pojazd zostanie zaparkowany na drodze publicznej, ale w miejscu nieprzeznaczonym do parkowania, to korzystający nadal ma obowiązek uiszczenia opłaty za parkowanie”. Sytuację zmieniła uchwała Naczelnego Sądu Administracyjnego z 9 października 2017 r., która jednoznacznie wskazała, że opłatę w strefie można pobierać wyłącznie na miejscach wyznaczonych znakiem pionowym i poziomym.
EOD,
        "examples" => [
            "Kierowca parkujący na trawniku w SPP otrzymuje darmowy postój, podczas gdy uczciwy obywatel płaci za miejsce wyznaczone.",
            "Mamy w Polsce strefy nieuczciwego parkowania, w których najbardziej opłaca się parkować... poza miejscami do parkowania",
            "Nieuczciwy kierowca za tydzień parkowania na przystanku być może zapłaci 100 zł mandatu, uczciwy kierowca musi zapłacić wielokrotnie więcej.",
            "Obecny system karze za uczciwość – opłata za 8h parkowania bywa wyższa niż teoretyczny mandat, który i tak rzadko jest wystawiany.",
            "Przepisy tworzą zachęty ekonomiczne do nielegalnego parkowania.",
            "Przez wadliwe przepisy poslskie miasta toną w słupkach.",
            "Samorządy są bezsilne, bo Ministerstwo Infrastruktury odmawia zmiany definicji opłat, zasłaniając się kompetencjami MSWiA.",
            "Wadliwe przepisy skutkują niszczeniem zieleni i infrastruktury.",
            "Łączne opłaty dodatkowe w strefach płatnego parkowania przekroczyły 134 mln zł rocznie, podczas gdy mandaty za nielegalne parkowanie wyniosły zaledwie 42 mln zł – samorządy trzykrotnie surowiej karzą tych, którzy parkują legalnie. (Ranking Straży Miejskich, agendaparkingowa.pl/ranking-sm.html)",
            "W Opolu kierowcy parkujący niezgodnie z przepisami są traktowani prawie 9 razy łagodniej niż ci, którzy spóźnili się z opłatą parkingową. To najgorszy wynik w Polsce. (Ranking Straży Miejskich, agendaparkingowa.pl/ranking-sm.html)",
            "Gorzów Wielkopolski jest jedynym miastem wojewódzkim w Polsce, gdzie mandaty za nielegalne parkowanie przewyższają opłaty dodatkowe z SPP – wszędzie indziej system działa na odwrót. (Ranking Straży Miejskich, agendaparkingowa.pl/ranking-sm.html)"
        ],
        "law" => <<<EOD
Absolutnym minimum jest doprowadzenie do sytuacji, w której postój niezgodny z przepisany jest droższy, niż prawidłowy postój w strefie. Teraz jest na odwrót.

Pustuluję jednak czytelne i sprawiedliwe rozwiązanie: stoisz na wyznaczonym miejscu – płacisz za postój w strefie. Stoisz w strefie poza miejscem wyznaczonym – płacisz opłatę dodatkową zgodnie z regulaminem. Należy zauważyć, że kontroler strefy nie musi podejmować decyzji o tym, czy pojazd stoi zgodnie z przepisami czy nie. Musi jedynie ustalić, czy znajduje się on na wyznaczonym miejscu, czy poza nim (co już obecnie należy do jego obowiązków).

Oczywiście w sytuacji, w której kierowca poza postojem na miejscu niewyznaczonym np. stwarza zagrożenie w ruchu, naraża się inne rodzaje odpowiedzialności, np. usunięcie pojazdu z drogi na koszt właściciela.

W praktyce, proponuję wykreślenie z ustawy o drogach publicznych zwrotu „w wyznaczonym miejscu” w art. 13b u. 1 i 1a. Dodatkowo proponuję dopisanie w tej samej ustawie dodatkowego celu ustalania stref (art. 13b u. 2): „przeciwdziałaniu nielegalnemu parkowaniu”. Konieczne jest także zmiana art. 13f u. 1 tej ustawy z „Za nieuiszczenie opłat…” na „Za nieuiszczenie opłat lub zaparkowanie poza miejscem wyznaczonym…”.
EOD
    ],

    "2" => [
        "title" => "Parkowanie na chodniku",
        "ext" => "Mamy systemowe przyzwolenie na parkowanie na chodniku a przepisy które to regulują powstały... prawie 60 lat temu.",
        "desc" => <<<EOD
Przepisy umożliwiające parkowanie na chodniku całym pojazdem silnikowym zostały wprowadzone rozporządzeniem z 1967 r. a następnie przeniesione do przepisów ruchu drogowego w 1982 r. Ta historyczna zaszłość nie przystaje do obecnej rzeczywistości. 

Ten anachroniczny przepis utrwala u użytkowników dróg mylne przekonanie o możliwości parkowania w każdym miejscu, pod warunkiem pozostawienia „1,5 metra”. Wymusza także na zarządcach dróg ustawienia lasu znaków regulujących sposób parkowania, nawet jeśli miejsca postojowe są czytelnie wydzielone z drogi dla pieszych.

Przepisy sprzed półwiecza nie przystają też do obowiązujących przepisów techniczno-budowlanych, które definiują „Szerokość chodnika powinna być nie mniejsza niż 1,80 m)”.
EOD,
        "examples" => [
            "Art. 47 PRD to relikt z czasów, gdy liczba aut w Polsce była marginalna, dziś służy do dewastacji miast.",
            "Lasy znaków i słupków próbujących regulować chaos parkingowy.",
            "Ministerstwo Infrastruktury ignoruje własne standardy techniczne, pozwalając na parkowanie na chodnikach wbrew zasadom projektowania bezpiecznej przestrzeni.",
            "Nieczytelny i niespójny stan prawny regulujący społecznie ważnie obszar.",
            "Obecne przepisy zmuszają pieszych do slalomu między zderzakami na ich własnej drodze.",
            "Pieszy z wózkiem jest obywatelem drugiej kategorii wobec 2,5-tonowego SUV-a na chodniku.",
            "Samorządy wydają miliony na infrastrukturę dla pieszych, której nie sposób uchronić przed zniszczeniem.",
            "Szkodliwy mit o „pozostawieniu półtora metra” jako jedynym warunku prawidłowego parkowania.",
            "W Polsce nadal budujemy chodniko-parkingi bazując na przepisach sprzed 60 lat."
        ],
        "law" => <<<EOD
Postuluję możliwość postoju pojazdu w całości na chodniku wyłącznie w miejscach przeznaczonych (infrastrukturą lub znakami).

Chcę odwrócić obecną sytuację – samochód stojący wszystkimi kołami na drodze dla pieszych nie powinien być standardem, a budzić zdziwienie.

Wymagane jest napisanie od nowa art. 47 przepisów o ruchu drogowym, z uwzględnieniem definicji części drogi dla pieszych oraz nowym, bardziej rygorystycznym podejściem do parkowania całym pojazdem na drodze dla pieszych.
EOD
    ],
    "3" => [
        "title" => "Niskie mandaty",
        "ext" => "Od 22 lat nie zmieniły się stawki mandatów za parkowanie. Typowy mandat to 100 zł.",
        "desc" => <<<EOD
Obecnie obowiązujące grzywny za wykroczenia związane z parkowaniem nie zostały zmienione od 22 lat. Mimo, że istotne części tzw. taryfikatora zostały w ostatnich latach urealnione. Zmiany te ominęły jednak pozycje związane z zatrzymaniem i postojem pojazdów. Sekcja K (zatrzymanie i postój) w aktualnie obowiązującym taryfikatorze ma identyczne stawki co sekcja tym samym tytule z 24 listopada 2003 roku.

Brak waloryzacji grzywien nakładanych w drodze mandatów karnych za wykroczenia związane z postojem pojazdów spowodował faktyczną depenalizację tych wykroczeń.

W sprawie dwukrotnie wypowiadało się MSWiA w odpowiedzi na interpelacje poselskie nr 2900 z 2024 r. i nr 7123 z 2025. w opinii resortu spraw wewnętrznych i administracji należy uznać za słuszną argumentację Państwa Posłów w zakresie potrzeby dokonania stosownej korekty rozporządzenia Prezesa Rady Ministrów w sprawie wysokości grzywien nakładanych w drodze mandatów karnych za wybrane rodzaje wykroczeń w obszarze zatrzymania i postoju”.

Prowadzi to do szeregu absurdów, np. jazda wzdłuż chodnika podlega karze grzywny w wysokości 1 500 złotych. Natomiast parkowanie z dala od krawędzi jezdni, które wymaga jazdy wzdłuż chodnika, nadal karane jest kwotą 100 zł. Mandat za nieprawidłowe parkowanie jest niższy od opłaty dodatkowej za złamanie regulaminu parkowania w strefie płatnego parkowania. Mandat za nieprawidłowe parkowanie również jest wielokrotnie niższy niż kara finansowa za jazdę bez biletu w środku komunikacji zbiorowej (np. 550 w Katowicach oraz 400 zł w Szczecinie).
EOD,
        "examples" => [
            "Pensja minimalna wzrosła w tym czasie z 800 zł do 4 806 zł.",
            "Kara za przejazd autobusem „na gapę” to nawet 550 zł, za nielegalne parkowanie 100 zł.",
            "Mandat za rzucenie papierka na chodnik to 500 zł, porzucenie na nim auta to mandat 100 zł.",
            "Przestarzały taryfikator powoduje faktyczną depenalizację patoparkowania.",
            "Waloryzacja taryfikatora za przekraczenia prędkości spowodowała faktyczną zmianę w zachowaniu kierowców.",
            "Wystawienie jednego mandatu kosztuje budżet publiczny średnio ponad 1 700 zł – kilkanaście razy więcej niż jego nominalna wartość. Dla straży miejskiej w Zielonej Górze to aż 6 994 zł za jeden mandat. (Ranking Straży Miejskich, agendaparkingowa.pl/ranking-sm.html)",
            "Straże miejskie pokrywają z mandatów średnio zaledwie 8,2% własnego budżetu – reszta pochodzi z kieszeni podatnika, a nie z kar dla łamiących przepisy. (Ranking Straży Miejskich, agendaparkingowa.pl/ranking-sm.html)",
            "Najlepsza straż miejska w Polsce wystawia niecały jeden mandat dziennie na strażnika. Dla większości – jeden mandat co dwa dni. (Ranking Straży Miejskich, agendaparkingowa.pl/ranking-sm.html)"
        ],
        "law" => <<<EOD
Proponuję waloryzację wszystkich pozycji w sekcji K („Zatrzymanie i postój”) o 300% – czyli wyraźnie poniżej wskaźnika wzrostu pensji minimalnej. Równocześnie postuluję uzupełnienie art. 38 § 2 Kodeksu wykroczeń („Recydywa wielokrotna”) o art. 97 („Naruszenie przepisów o bezpieczeństwie lub porządku w ruchu drogowym”).

W efekcie, sankcja dla kierowcy, który dokonał wykroczenia zw. z parkowaniem jeden raz, będzie odczuwalna, ale nie bardzo uciążliwa. Natomiast uciążliwość tej sankcji wzrośnie znacznie wobec recydywistów.
EOD
    ],
    "4" => [
        "title" => "Niszczenie zieleni",
        "ext" => "Przepisy w ogóle nie definiują pojęcia zieleni lub roślinności. Niszczenie zieleni jest bezkarne.",
        "desc" => <<<EOD
Przepisy o ruchu drogowym nie zawierają słów „zieleń” lub „trawa”. Parkowanie na trawnikach, zieleni urządzonej lub w parku nie są zabronione. Straż miejska może korzystać jedynie z kodeksu wykroczeń, który mówi jednak o „niszczeniu lub uszkadzaniu roślinności”. Zdecydowana większość straży miejskich oczekuje dowodu, że konkretna czynność parkowania doprowadziła do uszkodzenia roślinności.

To jednak tylko część problemu. Konieczność korzystania z kodeksu wykroczeń uniemożliwia strażnikom miejskim założenie blokady na tak zaparkowany pojazd ani nałożenia punktów karnych. Co więcej, nie ma wtedy zastosowania art. 96/3 kodeksu wykroczeń, który umożliwia ukarania właściciela pojazdu za niewskazanie sprawcy wykroczenia.
EOD,
        "examples" => [   
            "Brak możliwości odholowania auta kierowcy stojącego na trawie.",
            "Brak możliwości przyznania punktów karnych dla osób niszczących przyrodę samochodem.",
            "Brak możliwości założenia blokady na auto kierowcy niszczącego zieleń.",
            "Każdy klepisko w mieście było kiedyś trawnikiem, który zginął pod kołami aut.",
            "Konieczne są nadzwyczajne środki i determinacja strażników miejskich, żeby nałożyć jakąkolwiek karę dla sprawców niszczenia zieleni.",
            "Parkowanie na trawie jest w Polsce 'legalne przez zaniechanie' ustawodawcy.",
            "Teren przeznaczony na zieleń, który zostanie zdewastowany przez kierowców całkowicie traci ochronę prawną. Zniszczony trawik staje się legalnym parkingiem.",
            "Teren przeznaczony na zieleń, który zostanie zdewastowany przez kierowców całkowicie traci ochronę prawną."
        ],
        "law" => <<<EOD
Najprostsze rozwiązanie, polegające na wprowadzeniu zakazu parkowania na „zieleni lub terenie przeznaczonym na zieleń” spowodowałoby w mojej ocenie masowe „utwardzanie” istniejących terenów zielonych, które do tej pory służyły jako legalne lub nielegalne miejsca postojowe.

Dlatego proponujemy jedynie Uzupełnienia art. 45 ust. 1 przepisów o ruchu drogowym o pozycję 11) „niszczenia lub uszkadzania roślinności” oraz uzupełnienie taryfikatora mandatów o stosowną pozycję powielającą kwotę wskazaną w art. 144 kodeksu wykroczeń (tj. 1000 zł).

Rozwiązuje to co prawda jedynie część problemu, ale daje więcej narzędzi strażom miejskim i nie wywołuje niezamierzonych efektów ubocznych.
EOD
    ],

    "5" => [
        "title" => "Masowe unikanie mandatów",
        "ext" => "Procedura mandatowa jest absurdalnie skomplikowana. Wystawienie stuzłotowego mandatu to kilkanaście godzin pracy.",
        "desc" => <<<EOD
W myśl kodeksu wykroczeń oraz kodeksu postępowania w sprawach o wykroczenia, sankcje nakłada się na sprawcę wykroczenia. Wymóg ten, w połączeniu z powszechnością tych wykroczeń istotnie obniża nieuchronność kary. W kodeksie postępowania w sprawach o wykroczenia nie występuje tzw. fikcja doręczenia przesyłki.

Oznacza to, że straż miejska umorzy postępowanie, jeśli właściciel pojazdu nie odbierze listu poleconego z wezwaniem do wskazania sprawcy. Także wskazanie jako sprawcy obcokrajowca lub nieistniejącej osoby także zamyka postępowanie.

Problem ten jest widoczny w statystykach publikowanych przez Centrum Automatycznego Nadzoru nad Ruchem Drogowym. Wystawianie mandatów za przekroczenie prędkości odbywa się zgodnie z tym samym kodeksem co mandatów za nieprawidłowe parkowanie.

Przez cały 2024 r. urządzenia do automatycznej kontroli zarejestrowały w sumie 1 162 968 wykroczeń. W tym samym czasie inspektorzy nałożyli 568 627 mandatów. To oznacza, że niecałe 49 proc. sprawców przekroczenia prędkości lub przejazdu na czerwonym świetle zostało ukaranych.
EOD,
        "examples" => [
            "Mniej niż połowa postępowań mandatowych z fotoradarów kończy się mandatem. W przypadku parkowania odsetek ten jest jeszcze niższy.",
            "Recydywiści łamania przepisów ruchu drogowego masowo nie płącą mandatów.",
            "Patent „na obcokrajowca” jest powszechnie stosowanym sposobem na uniknięcie mandatu i punktów karnych.",
            "Wystawienie stuzłotowego mandatu za nielegalne parkowanie wymaga kilkunastu godzin pracy strażnika miejskiego.",
            "Procedura mandatowa jest uciążliwe dla służb i faktycznie chcących zapłacić mandat. Równocześnie pozstawia wiele furtek dla osób świadomie łamiących przepisy.",
            "76% mandatów straży miejskich dotyczy przepisów ruchu drogowego, a niemal wszystkie z nich to mandaty za parkowanie – straż miejska jest de facto strażą parkingową. (raport NIK o straży gminnej/miejskiej z 2016 roku)",
            "Prawdopodobieństwo otrzymania mandatu za nielegalne parkowanie w Polsce wynosi ułamki procenta. (Ranking Straży Miejskich, agendaparkingowa.pl/ranking-sm.html)",
            "W Polsce jest 407 formacji straży miejskiej/gminnej. Żadna z nich nie zbliża się do jednego mandatu parkingowego na strażnika dziennie. (Ranking Straży Miejskich, agendaparkingowa.pl/ranking-sm.html)"
        ],
        "law" => <<<EOD
Rozwiązaniem problemu jest domyślne karanie właściciela pojazdu. Podobnie jak ma to miejsce w przypadku nakładania opłat dodatkowych w strefie płatnego parkowania. Oczywiście właściciel pojazdu powinien móc skutecznie zwolnić się z obowiązku uiszczenia mandatu pod warunkiem doręczenia organowi dowodu potwierdzającego korzystanie z pojazdu przez osobę trzecią w postaci pisemnego oświadczenia osoby kierującej pojazdem, zawierającego jej dane.
EOD
    ],

    "6" => [
        "title" => "Za mało holowania",
        "ext" => "W Polsce holuje się tylko te samochody, które przeszkadzają innym samochodom.",
        "desc" => <<<EOD
Zgodnie z przepisami o ruchu drogowym (art. 130a), pojazd jest usuwany z drogi na koszt właściciela w przypadku pozostawienia go w miejscu, gdzie jest to zabronione i utrudnia ruch lub w inny sposób zagraża bezpieczeństwu. Niestety prawo drogowe nie definiuje „zagrożenia bezpieczeństwa”. W praktyce, pojazdy są usuwane głównie w przypadku zablokowania ruchu pojazdów, a nigdy, gdy blokują ruch pieszych.

Problem ten dosadnie zreferował Bartłomiej Zieliński, pierwszy zastępca komendant stołecznej straży miejskiej w Polsce na posiedzeniu Parlamentarnego Zespołu Bezpieczeństwa Ruchu Drogowego w dniu 16 października 2024. Wskazał on, że straż miejska w Warszawie przed usunięciem pojazdu zaparkowanego np. przed przejściem dla pieszych, czeka na sytuację „rzeczywistego zagrożenia”, tj. na sytuację, w której przed przejściem znajduje się pieszy a na drodze pojazd. Dopiero tak udokumentowana sytuacja jest w opinii warszawskich sądów wystarczającą przesłanką do usunięcia pojazdu.

W polskich miastach wojewódzkich usuwa się z drogi na podstawie z art. 130a średnio zaledwie 3,5 samochodu na dobę (dane za 2024). To zatrważająco mało zważywszy na skalę zjawiska.

W praktyce oznacza to brak możliwości usunięcia pojazdów ograniczających swobodę poruszania się pieszych.

W obecnym stanie prawnym istnieje szereg wypadków, w których nieprawidłowo zaparkowany pojazd powoduje realne zagrożenie życia i zdrowia ludzi albo mienia w wielkich rozmiarach, a organy państwa nie dysponują żadnym środkiem prawnym w celu fizycznego przywrócenia stanu zgodności z prawem. Stan taki – skrajnej niezdolności Państwa do działania wywołanej barierą prawną – narusza art. 2 Konstytucji RP w zakresie, w jakim wymaga on, aby system prawa tworzył spójne i wykonalne normy prawne, umożliwiające funkcjonowanie Państwa i ochronę wartości takich jak życie i zdrowie człowieka.

Ten stan prawny funkcjonuje w ramach powszechnego zjawiska nieprawidłowego parkowania samochodów w polskich miastach oraz regulacji prawnych, które pozostają wobec tego zjawiska nieskuteczne w aspekcie szerszym niż tylko związany z holowaniem pojazdów.

EOD,
        "examples" => [
            "Aktywista, który postawił Skodę Felicję na tzw. placu Pięciu Rogów w Warszawie był bezkarny właśnie dlatego, że nie było żadnych podstaw do odholowania jego pojazdu.",
            "Obecny tryb art. 130a PRD chroni mienie sprawcy bardziej niż bezpieczeństwo innych uczestników ruchu.",
            "Państwo polskie wykazuje skrajną niezdolność do usuwania wraków i aut patoparkujących z kluczowych arterii pieszych.",
            "Pojazd zasłaniający widoczność przy przejściu powinien znikać z drogi natychmiast, bez dyskusji o 'stopniu zagrożenia'.",
            "Przepisy nie pozwalają usuwać pojazdów z dróg pożarowych, o ile 'nie utrudniają ruchu' w danej sekundzie.",
            "Słynne „betonowe auto z Łodzi” nie zostało odholowane przez łódzką SM właśnie z powodu wadliwych przepisów.",
            "Warszawa odpowiada za ponad 64% wszystkich odholowań w miastach wojewódzkich. Rzeszów i Zielona Góra w 2024 roku nie odholowały żadnego pojazdu. (Ranking Straży Miejskich, agendaparkingowa.pl/ranking-sm.html)",
            "Zaledwie 0,8% holowań dotyczy pojazdów stwarzających zagrożenie – jedynej kategorii, która obejmuje auta zasłaniające przejścia dla pieszych. (Ranking Straży Miejskich, agendaparkingowa.pl/ranking-sm.html)"
        ],
        "law" => <<<EOD
Proponuję, aby w ustawie prawo o ruchu drogowym art. 130a w ust. 1 pkt 1 przyjął postać:
1) pozostawienia pojazdu:
  a) z naruszeniem art. 49 ust. 1 pkt 1-11;
  b) w przypadkach innych niż określone w lit. a, w miejscu, gdzie jest to zabronione oraz utrudnia ruch, w tym ruch pieszych lub rowerzystów, lub w inny sposób zagraża bezpieczeństwu;”.
EOD
    ]
];
    


$FORMS = [
    "email" => "krótkie, dosadne pismo opisujące problem",
    "complaint" => "formalną skargę, koncentrującą się na opisie problemu",
    "proposal" => "formalny wniosek, zawierający opis problemu oraz propozycje rozwiązań"
];

$TARGETS = [
    "Poseł_Posłanka" => [
        "title" => "Posła/Posłanki",
        "forms" => ["email", "complaint", "proposal"],
        "formal" => "Szanowny Pan/Szanowna Pani\n____ _____\nPoseł/Posłanka na Sejm\nKancelaria Sejmu\nul. Wiejska 4/6/8\n00-902 Warszawa",
        "selector" => "parlamentary",
        "badge" => "Nowa opcja"
    ],
    "Premier" => [
        "title" => "Premiera",
        "forms" => ["email", "complaint", "proposal"],
        "formal" => "Szanowny Pan\nDonald Tusk\nPrezes Rady Ministrów\nAl. Ujazdowskie 1/3\n00-583 Warszawa",
        "form" => "https://www.gov.pl/web/premier/formularz-kontaktowy2"
    ],
    "Minister" => [
        "title" => "Ministra Infrastruktury",
        "forms" => ["email", "complaint", "proposal"],
        "formal" => "Szanowny Pan\nDariusz Klimczak\nMinister Infrastruktury\nAl. Ujazdowskie 1/3\n00-583 Warszawa",
        "email" => "sekretariatDKlimczaka@mi.gov.pl",
        "note" => "Na ten moment nie polecany – zdążyli się utwardzić"
    ],
    "MSWiA" => [
        "title" => "Ministra Spraw Wewnętrznych i Administracji",
        "forms" => ["email", "complaint", "proposal"],
        "formal" => "Szanowny Pan\nMarcin Kierwiński\nMinister Spraw Wewnętrznych i Administracji\nul. Stefana Batorego 5\n02-591 Warszawa",
        "email" => "kontakt@mswia.gov.pl",
        "note" => "Na ten moment nie polecany – zdążyli się utwardzić"
    ],
    "RPO" => [
        "title" => "Rzecznika Praw Obywatelskich",
        "forms" => ["email", "complaint"],
        "formal" => "Szanowna Pani\nSylwia Gregorczyk-Abram\nRzecznik Praw Obywatelskich\nal. Solidarności 77\n00-090 Warszawa",
        "form" => "https://formularze.brpo.gov.pl/formularz_wniosek_ogolny"
    ],
    "Członek_INF" => [
        "title" => "Członka/ini Sejmowej Komisji Infrastruktury",
        "forms" => ["email", "complaint", "proposal"],
        "formal" => "szanowny pan/szanowna pani\n____ _____\nposeł/posłanka na sejm\nkancelaria sejmu\nul. wiejska 4/6/8\n00-902 warszawa",
        "selector" => "infrastructure_committee_member"
    ],
    "Komisja_PET" => [
        "title" => "Parlamentarnej Komisji Wniosków i Petycji",
        "forms" => ["proposal"],
        "formal" => "Parlamentarna Komisja Wniosków i Petycji\nSejm Rzeczypospolitej Polskiej\nul. Wiejska 4/6/8\n00-902 Warszawa",
        "form" => "https://www.sejm.gov.pl/sejm10.nsf/contact.xsp?type=PET"
    ]#,
    #"Prezydent(ka) miasta" => [
    #    "title" => "Prezydenta/Prezydentki miasta",
    #    "forms" => ["email", "complaint"],
    #    "formal" => "Szanowny Pan/Szanowna Pani\n____ _____\nPrezydent/Prezydentka miasta ___"
    #]#
    #"Radna(y)" => [
    #    "title" => "Radnego/Radnej",
    #    "forms" => ["email", "complaint"],
    #    "formal" => "Szanowny Pan/Szanowna Pani\n____ _____\nRadna/Radny miasta ___"
    #]
];

$INTRO = <<<EOD
Jednym z podmiotów, który zauważa to, jak powszechnym problemem jest nieprawidłowe parkowanie w polskich miastach, jest Najwyższa Izba Kontroli. W swoim raporcie „Wyboista droga do ograniczenia ruchu samochodowego w miastach” z 18 grudnia 2024 pisze:

  „Do problemów wskazywanych jako najistotniejsze należały: parkowanie samochodów na chodnikach i w niewyznaczonych do tego miejscach, zakorkowane miejskie drogi, brak spójnej i bezpiecznej sieci dróg rowerowych, brak sprawnej i dostępnej komunikacji miejskiej, niedoświetlone przejścia dla pieszych, hałas i zanieczyszczenie powietrza”

Trudno przeoczyć także „Założenia ustawy o przestrzeni” z 22 grudnia 2024 roku opracowane przez Rzecznika Praw Obywatelskich. W dokumencie autorzy postulują między innymi (s. 40):

  „d. należy umożliwić odholowanie każdego pojazdu zaparkowanego niezgodnie z przepisami wraz z otwarciem (na określonych zasadach) dostępu do usług holowniczych.”

Rzecznik odnosił się także do tej sprawy w swoim piśmie V.511.229.2024.TS 4 czerwca 2024 roku:

  „Z tego też względu, pełna realizacja podstawowego celu, któremu ma służyć droga dla pieszych, powinna być zagwarantowana przez odpowiednie działania władz państwowych (w tym działania prawotwórcze) i nie może doznawać uszczerbku kosztem innych funkcji, które pełni ta droga, w tym w wyniku nieprawidłowego postoju pojazdów samochodowych”

Nie można zignorować także kilkuset głosów obywateli, którzy wzięli udział w konsultacjach poselskiego projektu ustawy o zmianie ustawy o drogach publicznych (SH-020-287/24):

  - „Zobligowanie samorządów do ogłoszenia przetargów, wyznaczenia miejsc i możliwość odholowania przez lawetę auta zaparkowanego na zieleńcu czy na chodniku nie zostawiając 1,5 metra. Koszty odholowania i parkingu pokrywa sprawca”

  - „Jestem za rozwiązaniem, które sprawi, aby parkowanie było możliwe jedynie w strefach do tego wyznaczonych (np. liniami i kolorami jak w Barcelonie), natomiast stawanie poza wyznaczonymi strefami powinno być surowo karane — wprowadzenie ogólnokrajowego mandatu o min. wysokości 500 zł za parkowanie w miejscu do tego nie przeznaczonym, do tego holowanie i poniesienie kosztów holowania i parkingu”

  - „Biorąc pod uwagę skalę zjawiska, jakim jest »samochodoza« i »patoparkowanie« niezbędne są dalsze działania w tym kierunku jak np. zwiększanie ilości możliwych działań podejmowanych przez straże miejskie i policję, podniesienie wysokości mandatów lub kar administracyjnych za wykroczenia oraz zwiększenie ich ściągalności, upowszechnienie odholowywania źle zaparkowanych pojazdów czy szeroko zakrojone zmiany w infrastrukturze drogowej i obowiązującym prawie”
EOD;

$MODEL_PRICING = [
    'gpt-6-luna' => ['prompt' => 0.10, 'completion' => 0.50],
    'gpt-6.1-terra' => ['prompt' => 1.00, 'completion' => 5.00],
    'gpt-5-nano' => ['prompt' => 0.05, 'completion' => 0.40],
    'gpt-5-mini' => ['prompt' => 0.25, 'completion' => 2.00],
    'gpt-4o-mini' => ['prompt' => 0.15, 'completion' => 0.60],
    'gpt-5' => ['prompt' => 1.25, 'completion' => 10.00],
    'gpt-3.5-turbo' => ['prompt' => 0.50, 'completion' => 1.50],
    'gemini-2.5-flash' => ['prompt' => 0.30, 'completion' => 2.50],
    'gemini-2.5-pro' => ['prompt' => 1.25, 'completion' => 10.0],
];
