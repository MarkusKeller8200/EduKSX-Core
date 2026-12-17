---
name: github-ablauf
description: Abläufe auf GitHub für EduKSX-Core – Issue anlegen, Meilensteine, Release vorbereiten, Repository-Einstellungen, Blueprint-Update und Abschluss eines Chats. Verwenden, bevor ein Issue, ein PR, eine Version oder eine Einstellung angefasst wird.
---

# GitHub-Ablauf

Die Leitplanken stehen in `AGENTS.md` und gelten immer. Hier stehen die Abläufe dazu; ausführlich in
`docs/GITHUB-ABLAUF.md`.

## Issue anlegen

- Eine Sache je Issue, auch Teilpunkte. Art per Label `fehler`, `verbesserung` oder `funktion`; dazu `triage`, bis
  Projektverantwortliche:r freigibt.
- Am Ende die Testliste «Zum Testen abhaken:» mit Kästchen `- [ ]`. Ein Issue mit offenen Kästchen öffnet der
  Workflow beim Schliessen wieder.
- Meilenstein: der laufende Release-Meilenstein, sonst ordnet der Workflow die Sammlung (Fehler, Verbesserungen,
  Funktionen) über das Label zu. Meilensteine per REST-API oder Kommentar `/milestone …` auf dem Admin-Issue
  (`.github/blueprint/MILESTONE-ADMIN.md`); kein eigenes Planungs-Issue je Meilenstein.
- Beim Start `_2 in Arbeit`, nach Push bzw. Deployment `_3 Beta-Test`. Commits und PRs mit `Refs #n`.

## Release

1. Vorabversion zum Testen: `X.Y.Z-beta.N` (nur TEST). DEV-Versionen (`release.py dev-version`) nur auf DEV, nie in
   `VERSION`.
2. Finale Version erst, wenn alle Issues im Release-Meilenstein geschlossen sind und keines mehr auf `_3 Beta-Test`
   steht; sonst legt `release.yml` kein Release an. Ein eigener Release-Workflow ruft dafür
   `release.py regel-pruefen` und `meilenstein-abschliessen` auf.
3. Im Chat ankündigen, was hineinkommt, und auf die Bestätigung von Projektverantwortliche:r warten.
4. `python3 .github/blueprint/release.py set X.Y.Z --commit` auf einem Branch, PR «Version X.Y.Z». Nach dem Merge legt `release.yml` Tag und
   Release an, schliesst den Meilenstein und legt den nächsten an – auch beim ersten Release.
5. Vor dem Release muss die CI auf `main` grün sein. Nach einzelnen Pushes nicht warten, sondern den letzten Lauf zu
   Beginn der nächsten Arbeit prüfen.

Die Anwendung zeigt die Stufe als Stempel hinter der Version (`release.py build-info --stufe …`); nur «stabil» ohne
Stempel.

## Repository-Einstellungen

- Merge-Optionen, Topics, Rulesets, Actions, Dependabot … nur in `.github/blueprint.toml` ändern, per PR. Nach dem
  Merge setzt sie der Workflow «Einstellungen anwenden» (Secret `BLUEPRINT_ADMIN_TOKEN` trägt Projektverantwortliche:r ein).
- Einstellungen ohne API: `python3 .github/blueprint/von_hand.py` listet sie mit Seite, Schalter und Sollwert. Ein
  Agent darf sie im eingebauten Browser setzen, **nur nach ausdrücklicher Zustimmung** von Projektverantwortliche:r im Chat;
  Bestätigungen (Passkey, Passwort) macht Projektverantwortliche:r selbst. Danach die Kennung in
  `[konformitaet] von_hand_erledigt` eintragen (per PR).

## Blueprint-Werkzeuge

Einrichten und Aktualisieren laufen vom Blueprint aus, nicht aus diesem Repository:

```sh
git clone https://github.com/MarkusKeller8200/my-github-blueprint ../my-github-blueprint
python3 ../my-github-blueprint/.github/blueprint/apply.py --ziel . --probelauf
```

`apply.py --ziel . --aktualisieren` übernimmt nur, was das Projekt braucht. Montags schlägt der Workflow «Blueprint
aktualisieren» neue Stände als PR vor.

## Branches

Branches werden nach dem Merge gelöscht (Einstellung «Automatically delete head branches» und Workflow
`branch-aufraeumen.yml`). Für einen Folge-PR einen neuen Branch anlegen.

## Abschluss eines Chats oder Threads

Ist alles erledigt, was im Chat bzw. Thread besprochen wurde: `docs/UEBERGABE.md` nachführen (Stand, offene Punkte
mit Issue und Status, Entscheide mit Datum; dazu `docs/PROJEKTSTAND.md`), per Commit bzw. PR mit `Refs #n`, danach
schliessen. Bleibt etwas offen (Antwort, Test, Merge), bleibt er offen.
