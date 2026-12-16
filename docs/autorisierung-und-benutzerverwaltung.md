# Autorisierung & Benutzerverwaltung – Testreferenz

Dieses Dokument beschreibt den Soll-Flow der Anwendung rund um **Login, Rollen, Benutzerverwaltung (Admin), zugewiesene Kitas und Slider**. Es dient Anwendern als Anhaltspunkt für Funktionstests.

## Grundprinzip

- Es gibt genau zwei Rollen: `ROLE_ADMIN` (Administrator) und `ROLE_USER` (eine Kita).
- **Jede Kita ist ein Benutzerkonto** – es gibt keine separate Kita-Entität.
- Der Admin verwaltet alle Benutzer und legt fest, **welchen Kitas ein Ersteller Inhalte zuweisen darf** ("Zugewiesene Kitas" bzw. "Allen Kitas zuweisen").
- Jede Kita hat genau **einen Slider** (TV-Anzeige), der per 4-stelliger PIN mit einem oder mehreren Geräten gekoppelt wird.

---

## 1. Gesamt-Flow: Login → Rolle → Berechtigungen (Aktivitätsdiagramm)

```mermaid
flowchart TD
    Start([Aufruf /admin]) --> Login[Formular-Login\nBenutzername + Passwort]
    Login -->|Anmeldedaten falsch| LoginFehler[Fehlermeldung,\nzurück zum Login]
    LoginFehler --> Login
    Login -->|Anmeldung erfolgreich| RolleCheck{Rolle?}

    RolleCheck -->|ROLE_ADMIN| AdminDash["Weiterleitung:\n/management/admin"]
    RolleCheck -->|ROLE_USER| UserDash["Weiterleitung:\n/management/user"]

    subgraph AdminBereich [Admin-Bereich - nur ROLE_ADMIN]
        AdminDash --> A1[Benutzer / Kita anlegen\nRolle immer ROLE_USER]
        AdminDash --> A2["Benutzer bearbeiten:\n- Benutzername\n- Passwort\n- Geräte-PIN (TV)\n- 'Zugewiesene Kitas'\n- 'Allen Kitas zuweisen'"]
        AdminDash --> A3[Benutzer löschen]
        AdminDash --> A4["Zentrale Inhalte anlegen/bearbeiten\n(Bild oder Artikel)"]
        AdminDash --> A5[Eigenes Passwort ändern]
        A4 --> Sync
        A1 --> Sync
        A2 --> Sync["AudienceSynchronizer:\nslider_item-Zeilen für alle\nerlaubten Empfänger-Kitas\nanlegen/entfernen"]
    end

    subgraph UserBereich [Kita-Bereich - ROLE_USER]
        UserDash --> U1["Eigene Inhalte anlegen/bearbeiten\nZielgruppe nur aus eigenen\nzugewiesenen Kitas wählbar"]
        UserDash --> U2["Eigenen Slider verwalten:\n- Reihenfolge ändern\n- Slide aktivieren/deaktivieren"]
        UserDash --> U3[Slide-Dauer einstellen]
        UserDash --> U4[Eigenes Passwort ändern]
        U1 --> Sync
    end

    Sync --> Slider["Slider der Empfänger-Kita\nzeigt Inhalt (sofern aktiviert)"]

    Slider --> TV["TV ruft /slider/display (oder /) auf,\nPIN-Eingabe → Slider der Kita\nwird ohne Login angezeigt"]
```

**Hinweis für Tests:** Die Anmeldung liegt unter `/admin`; `/login` leitet dauerhaft (301) dorthin um. Ein Admin, der `/management/user` aufruft, wird automatisch auf `/management/admin` umgeleitet. Eine Kita, die `/management/admin` aufruft, erhält **403 Access Denied** (`access_control` verlangt `ROLE_ADMIN`).

---

## 2. Benutzerverwaltung & Kita-Zuweisung (Sequenzdiagramm)

```mermaid
sequenceDiagram
    actor Admin
    participant App as Anwendung
    participant DB as Datenbank
    actor Kita as Kita-Benutzer

    Admin->>App: Login (ROLE_ADMIN)
    App-->>Admin: Admin-Dashboard /management/admin

    Admin->>App: Neue Kita anlegen (Benutzername, Passwort)
    App->>DB: user speichern (roles = ROLE_USER)
    App->>DB: bestehende "an alle"-Inhalte von Erstellern<br/>mit "Allen Kitas zuweisen" an die neue Kita ausspielen
    App-->>Admin: Kita erscheint in Benutzerliste

    Admin->>App: Kita bearbeiten: "Zugewiesene Kitas" wählen<br/>oder "Allen Kitas zuweisen"
    App->>DB: user_publish_target bzw. publish_to_all aktualisieren
    App->>DB: Slider-Einträge synchronisieren<br/>(Inhalte bei entfernten Zielen zurückziehen,<br/>"an alle"-Inhalte bei neuen Zielen ausspielen)

    Admin->>App: Geräte-PIN für Kita setzen (4-stellig)
    App->>DB: device_pin speichern

    Kita->>App: Login (ROLE_USER)
    App-->>Kita: Kita-Dashboard /management/user
    Kita->>App: Inhalt anlegen, Zielgruppe wählen
    Note over Kita,App: Auswählbar sind nur vom Admin zugewiesene Kitas.<br/>Der eigene Slider erhält den Inhalt immer.
    App->>DB: content + slider_item je Empfänger anlegen
```

---

## 3. Slider: Wer darf was? (Sequenzdiagramm inkl. TV)

```mermaid
sequenceDiagram
    actor Ersteller as Ersteller (Admin oder Kita)
    actor Konsument as Empfänger-Kita
    participant App as Anwendung
    participant TV as TV-Gerät (ohne Login)

    Ersteller->>App: Inhalt anlegen/bearbeiten/löschen
    Note over Ersteller,App: ContentVoter: nur Ersteller selbst<br/>oder Admin darf EDIT/DELETE

    App->>Konsument: Inhalt erscheint im Slider ("Mein Slider")
    Konsument->>App: Reihenfolge ändern / Slide deaktivieren
    Note over Konsument,App: SliderItemVoter MANAGE: Empfänger darf sortieren.<br/>TOGGLE nur für eigene Inhalte.<br/>Zugewiesene Fremdinhalte bleiben immer aktiv.

    TV->>App: /slider/display aufrufen, PIN eingeben
    App-->>TV: Cookie setzen, Weiterleitung auf /slider/{slug}
    loop regelmäßige Abfrage (tv.js)
        TV->>App: /slider/{slug}/content
        alt PIN stimmt mit Kita überein
            App-->>TV: aktivierte Slides in Reihenfolge
        else PIN geändert/entfernt
            App-->>TV: "unlinked" → zurück zur PIN-Eingabe
        end
    end
```

---

## 4. Datenmodell (Klassendiagramm)

```mermaid
classDiagram
    class User {
        +username
        +roles : ROLE_ADMIN | ROLE_USER
        +password (gehasht)
        +slug (für /slider/slug)
        +durationBetweenSlides
        +devicePin (nur Admin setzt)
        +publishToAll : bool
    }

    class Content {
        +type : Bild | Artikel
        +title
        +imageUrl / content
        +audienceAll : bool
    }

    class SliderItem {
        +displayOrder
        +isEnabled
    }

    User "1" --> "*" Content : erstellt
    User "*" --> "*" User : publishTargets\n(user_publish_target)
    Content "1" --> "*" SliderItem : wird ausgespielt als
    User "1" --> "*" SliderItem : Konsument\n(eigener Slider)
```

---

## 5. Checkliste für Funktionstests

### Login & Rollen
- [ ] Login mit falschen Daten schlägt fehl, Fehlermeldung erscheint.
- [ ] Admin landet nach Login auf `/management/admin`, Kita auf `/management/user`.
- [ ] Groß-/Kleinschreibung des Benutzernamens spielt beim Login keine Rolle (`KITA-A` meldet `kita-a` an).
- [ ] Wer bereits angemeldet ist und `/admin` aufruft, landet direkt im eigenen Dashboard.
- [ ] Kita kann `/management/admin` nicht aufrufen (403 Access Denied).
- [ ] Admin wird von `/management/user` auf das Admin-Dashboard umgeleitet.
- [ ] Eine Kita kann über "Anleitung" in der Kopfzeile das Benutzerhandbuch als PDF herunterladen; der Admin sieht den Link nicht, ohne Anmeldung führt die Adresse zur Anmeldung.
- [ ] Logout beendet die Sitzung.
- [ ] Mit "Angemeldet bleiben" bleibt die Anmeldung 30 Tage bestehen, auch nach dem Schließen des Browsers; ohne den Haken endet sie mit der Sitzung.
- [ ] Passwortfelder lassen sich über das Augen-Symbol im Klartext anzeigen und wieder verbergen.
- [ ] Der Umschalter in der Kopfzeile wechselt zwischen hellem und dunklem Design; die Wahl bleibt auf dem Gerät gespeichert, ohne Wahl gilt die Geräteeinstellung.
- [ ] Das Einstellungssymbol in der Kopfzeile des Dashboards öffnet die Einstellungen (Kita: Anzeigedauer und Passwort; Admin: Passwort) in einem Fenster über der Seite. Kommt ein Formular daraus mit Fehlern zurück, ist das Fenster gleich wieder offen.

### Benutzerverwaltung (nur Admin)
- [ ] Admin kann neue Kita anlegen; sie erscheint in der Benutzerliste.
- [ ] Ab neun Kitas steht über der Liste ein Suchfeld; es blendet alle Kitas aus, deren Name den Suchtext nicht enthält.
- [ ] Der Benutzername ist Pflicht und darf keinen Schrägstrich enthalten. Ein Name, der dieselbe Slider-Adresse ergäbe wie ein vorhandener (z. B. "Kita A" neben "kita-a"), wird abgelehnt.
- [ ] Admin kann Passwort einer Kita ändern.
- [ ] Admin kann das eigene Passwort im Dashboard ändern (aktuelles Passwort erforderlich).
- [ ] Admin kann einer Kita eine 4-stellige Geräte-PIN zuweisen; PIN muss eindeutig sein.
- [ ] Admin kann einer Kita beim Bearbeiten mit "Zufällige PIN vergeben" eine zufällige, systemweit eindeutige PIN geben; sie wird sofort gespeichert und angezeigt (Rückfrage, wenn die Kita schon eine PIN hat).
- [ ] Admin kann in der Kita-Liste mehrere Kitas ankreuzen und ihnen mit "Neue PINs vergeben" zufällige, systemweit eindeutige PINs geben (nach Rückfrage). Ausgefilterte Kitas sind nie Teil der Auswahl.
- [ ] Admin kann einer Kita "Zugewiesene Kitas" geben oder "Allen Kitas zuweisen" aktivieren.
- [ ] Admin kann Kita löschen; deren Inhalte, Slider-Einträge und Zuweisungen (als Ersteller wie als Ziel) verschwinden.
- [ ] Admin kann mehrere angekreuzte Kitas mit "Ausgewählte löschen" auf einmal löschen (nach Rückfrage); Admin-Konten in der Auswahl werden übergangen.
- [ ] Admin-Konten lassen sich nicht löschen.

### Inhalte & Zuweisung
- [ ] Kita sieht bei "Sichtbar für ausgewählte Kitas" nur die vom Admin zugewiesenen Kitas (sich selbst nicht – der eigene Slider erhält den Inhalt immer). Ohne zugewiesene Kitas erscheint keine Zielgruppen-Auswahl. Die Auswahl öffnet sich in einem Fenster über die Schaltfläche neben dem Speichern-Knopf; die Schaltfläche nennt die gewählte Zielgruppe (Foto, Bild bearbeiten, Artikel schreiben und bearbeiten).
- [ ] Zentrale Inhalte des Admins erscheinen im Slider aller erlaubten Kitas.
- [ ] Entzieht der Admin einer Kita ein Ziel, verschwinden dort die bereits ausgespielten Inhalte dieses Erstellers.
- [ ] Nur der Ersteller (oder Admin) kann einen Inhalt bearbeiten/löschen.
- [ ] Eigene Inhalte stehen mit dem neuesten zuerst. Listen mit mehr als zwölf Einträgen werden nicht länger als der Bildschirm und lassen sich in ihrem Feld scrollen.
- [ ] Artikeltext behält die Formatierung des Editors (Überschriften, fett, kursiv, unterstrichen, Listen, zentriert). Skripte, Bilder, Links und sonstiges eingefügtes HTML werden entfernt; der Text darin bleibt erhalten. Das gilt auch für Text, der in den Editor eingefügt wird.
- [ ] Ein Artikel hat entweder ein Bild oder eine Hintergrundfarbe. Ohne Bild und ohne Farbe wird er nicht gespeichert; beim Wechsel von Bild auf Farbe wird das Bild gelöscht. Auf dem Fernseher steht der Text eines Artikels ohne Bild über die ganze Breite auf der Farbe, mit dunkler Schrift auf hellen und heller Schrift auf dunklen Farben; der Name der Kita unten rechts bleibt auf jeder Farbe lesbar.
- [ ] Ein Artikel mit eigener Aufteilung ordnet bis zu vier Texte und bis zu acht Bilder selbst auf dem Bildschirm an: Die Elemente überlappen sich nicht, ragen nicht über den Bildschirm hinaus und sind nicht kleiner als die Mindestgröße; jeder Text hat eine von vier Schriftgrößen und eine eigene Schriftfarbe oder keine (dann hell oder dunkel, passend zum Hintergrund), und was in ihm steht, wird wie jeder Artikeltext bereinigt; ein Titel als eigenes Element lässt sich nicht mehr einfügen, eine Aufteilung, die schon einen hat, behält ihn (linksbündig, zentriert oder rechtsbündig); ein Bild wird ganz gezeigt oder füllt sein Feld mit einem gewählten Ausschnitt. Ein solcher Artikel steht immer auf einer Hintergrundfarbe. Eine Aufteilung, die eine dieser Regeln verletzt, wird nicht gespeichert.
- [ ] Die Bilder einer Aufteilung werden einzeln hochgeladen, sobald sie gewählt sind, und höchstens 3840 Pixel an der langen Kante gespeichert; der Fernseher bekommt von jedem einen Zuschnitt in der Größe seines Felds. Eine Aufteilung kann nur Bilder nennen, die zu diesem Artikel gehören oder die sein Ersteller dafür hochgeladen hat. Bilder, die die Aufteilung nicht mehr nennt, werden beim Speichern gelöscht, ebenso alle Bilder beim Löschen des Artikels oder der Kita. Bilder für einen nie gespeicherten Artikel verschwinden mit dem nächsten Upload ihres Besitzers, wenn sie älter als 24 Stunden sind.
- [ ] Bilder zu einem Artikel hochladen und das bisherige Bild eines Artikels in seine Aufteilung übernehmen kann nur dessen Ersteller oder der Admin (fremde Kita: 403); lädt der Admin für den Artikel einer Kita hoch, gehört das Bild dieser Kita.
- [ ] Ein neuer Artikel wird immer mit eigener Aufteilung angelegt; die Seite bietet sieben fertige Aufteilungen an, darunter die beiden bisherigen Darstellungen („Bild links, Text rechts“ und „Nur Text“). Ein Platz, der kein Bild bekommen hat, wird nicht gespeichert. Jede fertige Aufteilung hat zwei Texte: oben eine Überschrift in sehr großer Schrift, darunter oder daneben den Text. Die Texte eines Artikels mit eigener Aufteilung dürfen leer bleiben (ein Artikel ohne eigene Aufteilung braucht seinen Inhalt weiterhin); der Name des Artikels (Titel) ist immer nötig.
- [ ] Ein Artikel ohne eigene Aufteilung öffnet sich im bisherigen Formular und bietet dort „Aufteilung frei gestalten“ an: Die Seite beginnt mit der Aufteilung, die seiner bisherigen Darstellung entspricht, übernimmt sein Bild, setzt den Titel fett in den oberen und den Inhalt in den unteren Text. Erst das Speichern dort ändert den Artikel.
- [ ] Ein Artikel ohne eigene Aufteilung bleibt unverändert, solange beim Bearbeiten keine Aufteilung gesendet wird, und sieht auf dem Fernseher aus wie bisher.
- [ ] Der Titel eines Artikels steht linksbündig oder, wenn im Formular so gewählt, zentriert.
- [ ] Die Vorschau im Artikelformular, die Vorschau eines Dokuments, das Bereinigen eingefügten Textes und der Upload eines Bildes für eine Aufteilung sind nur angemeldet erreichbar. Die Vorschau eines gespeicherten Artikels zeigt nur dessen Ersteller oder dem Admin etwas (fremde Kita: 403) und speichert nichts.
- [ ] Fotos erscheinen aufrecht, auch wenn die Drehung nur in den Bilddaten (EXIF) vermerkt ist.
- [ ] Jedes Bildfeld (Fotos & Dokumente, Bild eines Artikels, Bild ersetzen) nimmt auch PDF- und Word-Dateien (DOC, DOCX, ODT, RTF) bis 25 MB an. Gespeichert und gezeigt wird ein Bild der ersten Seite, verkleinert wie ein Foto auf höchstens 3 MB. Dieses Bild zeigen schon vor dem Hochladen die Kachel der Foto-Vorschau und die Vorschau im Artikelformular; dabei wird nichts gespeichert. Die Schaltfläche im Dashboard heißt dann "Fotos & Dokumente" (Admin: "Bilder & Dokumente"), und die Bildfelder nennen PDF- und Word-Dateien.
- [ ] Ein beschädigtes oder passwortgeschütztes Dokument wird mit einer Meldung abgelehnt; es entsteht kein Inhalt.
- [ ] Fehlen auf dem Server LibreOffice (`soffice`) oder poppler (`pdftoppm`), bieten die Bildfelder nur Bilder an und lehnen Dokumente wie jede andere Datei ab, die kein Bild ist. `bin/update.sh` installiert beide Programme, wenn eines fehlt, und warnt, wenn das nicht gelingt.

### Slider
- [ ] Kita kann die Reihenfolge der Slides im eigenen Slider ändern: Zeile am Griff ziehen (Maus oder Finger) oder Griff fokussieren und Pfeiltasten hoch/runter drücken. Die Reihenfolge wird sofort gespeichert.
- [ ] Kita kann eigene Inhalte im Slider aktivieren/deaktivieren – wirkt nur auf ihren Slider.
- [ ] Von anderen zugewiesene Inhalte sind im Empfänger-Slider nicht aktivier-/deaktivierbar.
- [ ] Kita kann die Anzeigedauer pro Slide einstellen (1–60 Sekunden).
- [ ] Kita kann Slides anderer Kitas nicht verwalten (direkte URL-Aufrufe werden abgelehnt).

### TV-Anzeige (ohne Login)
- [ ] `/` zeigt die PIN-Eingabe direkt an (ohne Umleitung).
- [ ] `/slider/display`: korrekte PIN führt zum Slider der richtigen Kita.
- [ ] Ein bereits gekoppeltes Gerät landet beim erneuten Aufruf von `/slider/display` direkt im Slider.
- [ ] Falsche PIN wird abgelehnt.
- [ ] Eine Slider-Adresse, die zu keiner Kita gehört (z. B. `/slider/gibt-es-nicht`), antwortet mit "Seite nicht gefunden" (404), angemeldet wie unangemeldet. `/slider` ohne Namen zeigt Angemeldeten den eigenen Slider.
- [ ] Ändert/entfernt der Admin die PIN, zeigt das gekoppelte TV wieder die PIN-Eingabe ("unlinked").
- [ ] Slider zeigt unten rechts den Namen der Kita, deren Inhalte laufen (nicht die PIN).
- [ ] Admin sieht in der Benutzerliste und beim Bearbeiten, ob/mit welcher PIN der Slider erreichbar ist.
- [ ] Neue/aktivierte Inhalte erscheinen ohne Neuladen auf dem TV (regelmäßige Abfrage).
- [ ] Wird eine Kita umbenannt, zeigen ihre gekoppelten Fernseher weiter ihre Inhalte.
- [ ] Wird eine Kita gelöscht, zeigen ihre gekoppelten Fernseher wieder die PIN-Eingabe.
- [ ] Angemeldete Benutzer können die Vorschau jedes Sliders ansehen, auch wenn im selben Browser früher eine PIN eingegeben wurde.
