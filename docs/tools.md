# Werkzeuge für den Agenten

## Vertrag

Jedes Werkzeug implementiert `AiChat\Service\Tools\ToolInterface`:

| Methode | Zweck |
|---|---|
| `name(): string` | Eindeutiger Funktionsname für das Modell, z. B. `search_products` (Buchstaben, Ziffern, `_`). |
| `description(): string` | Kurze, eindeutige Beschreibung **auf Englisch** (geht an das Modell). |
| `parameters(): array` | JSON-Schema der Argumente: `type: object`, `properties`, `required`, optional `additionalProperties`. |
| `execute(array $arguments, SalesChannelContext $context): ToolResult` | Führt das Werkzeug aus. Die Argumente sind bereits mit `ToolArgumentValidator` geprüft. |

Ergebnis ist ein `ToolResult` (final readonly):

- `ToolResult::fromData(array $data, bool $isEmpty = false)` – Daten für das Modell; `isEmpty: true`,
  wenn die Suche nichts gefunden hat (der Agent kann dann anders antworten, statt etwas zu erfinden).
- `ToolResult::fromError(string $error)` – kurze englische Fehlermeldung für das Modell, `data` ist leer.

## Unterstützte Schema-Teilmenge (`ToolArgumentValidator`)

`validate(array $schema, array $arguments): ?string` gibt `null` zurück, wenn alles passt, sonst die
erste gefundene Fehlermeldung. Reihenfolge: erst alle Pflichtfelder, dann die Felder in der
Reihenfolge von `properties`.

| Schlüssel | Verhalten |
|---|---|
| `required` | Fehlt das Feld oder ist es `null` → `Missing required argument "x".` |
| `type: string` | nur PHP-String |
| `type: integer` | `int` oder ganzzahliger `float` (`5.0` ok, `5.5` und `"5"` nicht) |
| `type: number` | `int` oder `float` (kein String, kein Bool) |
| `type: boolean` | nur `true`/`false` (kein `1`, kein `"true"`) |
| `type: array` | JSON-Liste (`array_is_list`); ein JSON-Objekt ist kein Array. Elemente werden nur geprüft, wenn `items.type` gesetzt ist. |
| `enum` | typgenauer Vergleich; bei `integer` wird `5.0` vorher zu `5` |
| `minimum` / `maximum` | inklusive Grenzen, nur für Zahlen |
| andere Typen (`object`, …) und Schlüssel (`pattern`, `minLength`, …) | werden nicht geprüft |

Weitere Regeln:

- Unbekannte Argumente werden ignoriert – auch bei `additionalProperties: false`. Das Modell liefert
  manchmal Zusatzfelder; die Angabe im Schema ist nur ein Hinweis für das Modell.
- `null` ist für Nicht-Pflichtfelder erlaubt und wird nicht weiter geprüft.
- Der Validator normalisiert nicht: `execute()` bekommt `5.0` so, wie es kam. Werkzeuge casten selbst
  (`(int) $arguments['limit']`).

## Fehlerverhalten

- Fehlermeldungen sind kurz, englisch und nennen Feldname und Erwartung, z. B.
  `Argument "limit" must be of type integer.`, `Argument "sort" must be one of: price-asc, score.`,
  `Argument "limit" must be <= 10.`
- Meldungen enthalten **nie den übergebenen Wert** (er kann Fragetext des Kunden enthalten).
- Ungültige Argumente: Der Agent ruft `execute()` nicht auf, sondern gibt dem Modell
  `ToolResult::fromError($meldung)` zurück, damit es den Aufruf korrigieren kann.
- Vorschlag (noch nicht entschieden): Fehler in `execute()` (Shopware-Exception o. Ä.) werden im Werkzeug zu einem `fromError()` mit
  allgemeiner Meldung; Details nur ins Log, ohne Fragetext und ohne Zugangsdaten.
