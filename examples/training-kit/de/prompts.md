# Drei Prompts für deine eigene Schulung

Sie funktionieren mit jeder KI, die lange Texte lesen kann, auch mit einer auf dem eigenen Server.
**Vorher klären:** Darf deine Unterlage in dieses KI-Werkzeug? Läuft die KI nicht bei euch, geht alles, was du einfügst, an den Anbieter.

So gehst du vor: Prompt kopieren, unten Firmenblatt und Unterlage einfügen, absenden. Ein Thema je Durchgang.

## 1. Lerntext

```text
Schreibe aus der UNTERLAGE einen Lerntext für die Menschen, die im FIRMENBLATT unter „Wer geschult wird“ stehen.

Regeln:
- Nutze nur, was in der UNTERLAGE steht. Erfinde keine Regeln, Fristen, Namen oder Paragrafen.
- Fehlt etwas Wichtiges, schreibe [[FEHLT: was fehlt]] an diese Stelle.
- Anrede, Tonfall und Wortwahl wie im FIRMENBLATT.
- Höchstens 900 Wörter, kurze Sätze, je Abschnitt eine Regel und ein Beispiel aus dem Arbeitsalltag.
- Am Ende: „Das Wichtigste in fünf Sätzen“ und die Ansprechperson.
- Ausgabe als Markdown, ohne Kommentar davor oder danach.

FIRMENBLATT:
(hier einfügen)

UNTERLAGE:
(hier einfügen)
```

Speichere die Antwort als `lerntext.md`.

## 2. Fragen

```text
Erstelle aus der UNTERLAGE 20 Prüfungsfragen für die Menschen, die im FIRMENBLATT unter „Wer geschult wird“ stehen.

Regeln:
- Nutze nur, was in der UNTERLAGE steht. Reicht sie nicht für 20 gute Fragen, erstelle weniger.
- Frage nach dem richtigen Verhalten in einer Situation, nicht nach Paragrafen oder Definitionen.
- Je Frage genau 4 Antworten. 16 Fragen mit genau einer richtigen Antwort ("single"), 4 mit zwei oder drei richtigen ("multi"). Bei weniger Fragen im selben Verhältnis.
- Falsche Antworten sind plausible Fehler, kein Unsinn. Alle Antworten einer Frage sind ähnlich lang.
- Verteile die Position der richtigen Antwort gleichmäßig, aber ohne erkennbares Muster. Kein „alle genannten“, keine doppelte Verneinung.
- "explanation": ein bis zwei Sätze, warum die Antwort stimmt.
- "instructor_note": die Stelle der UNTERLAGE, auf der die Frage beruht (Überschrift oder kurzes Zitat).
- Anrede, Tonfall und Wortwahl wie im FIRMENBLATT.

Antworte nur mit gültigem JSON in genau dieser Form, ohne Text davor oder danach:

{
  "pools": [
    {
      "name": "Titel der Schulung",
      "description": "Ein Satz, worum es geht.",
      "questions": [
        {
          "original_number": 1,
          "text": "Frage?",
          "question_type": "single",
          "explanation": "Warum die Antwort stimmt.",
          "instructor_note": "Quelle: …",
          "answers": [
            {"text": "Antwort 1", "is_correct": false},
            {"text": "Antwort 2", "is_correct": true},
            {"text": "Antwort 3", "is_correct": false},
            {"text": "Antwort 4", "is_correct": false}
          ]
        }
      ]
    }
  ]
}

FIRMENBLATT:
(hier einfügen)

UNTERLAGE:
(hier einfügen)
```

Speichere die Antwort als `fragen.json` und importiere sie unter **Pools → Pools importieren**. Die Vorschau nennt jede Frage, die nicht passt, mit Grund.

## 3. Gegenprüfung

In einem **neuen** Chat, am besten mit einer anderen KI:

```text
Prüfe die FRAGEN gegen die UNTERLAGE. Du hast die Fragen nicht geschrieben und suchst Fehler.

Antworte mit zwei Tabellen (Nummer, Problem, Vorschlag):
A) Falsch: Eine Antwort ist falsch markiert, mehrdeutig oder widerspricht der UNTERLAGE.
B) Verbessern: höchstens fünf wichtige Punkte. Reine Stilfragen weglassen.

Prüfe:
- Steht die richtige Antwort wirklich so in der UNTERLAGE? Nenne die Stelle.
- Könnte eine als falsch markierte Antwort auch richtig sein?
- Enthält die Frage etwas, das nicht in der UNTERLAGE steht?
- Verrät Länge oder Wortwahl die richtige Antwort?
Gibt es keine Probleme, schreibe das. Erfinde keine.

UNTERLAGE:
(hier einfügen)

FRAGEN:
(hier fragen.json einfügen)
```

Die Gegenprüfung findet Fehler, ersetzt aber nicht den Menschen, der die Inhalte freigibt.
