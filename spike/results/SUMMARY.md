# Spike-Zwischenstand (Gate G0, teilweise)

Datum: 16.12.2026. Modellprüfung mit Ollama Cloud (vorhandener Key), Modell glm-5.4. Embedding-Prüfung mit lokalem Ollama auf dem Mac, Modell bge-m3. Ein Mittwald-Key lag nicht vor.

## Stand der Prüfaufgaben

| Task | Status | Kernbefund |
|---|---|---|
| 0.2 Store API | erledigt | 77 Treffer für „Grill“, Filtermöglichkeiten werden mitgeliefert; `limit` nicht angewandt; Kategorien-Route filtert nicht nach Begriff |
| 0.3 Function Calling | erledigt, mit Ollama statt Mittwald | 4 von 5 Dialogen wie erwartet, siehe `agent.md` |
| 0.4 Embeddings | erledigt, mit lokalem Ollama (bge-m3) statt Mittwald | 1024 Dimensionen, `dimensions` wird unterstützt, Batches bis 128, passende Paare 0,65 bis 0,77 gegen 0,44 unpassend, siehe `embeddings.md` |
| 0.5 Key-Feld im Admin | erledigt | Feldtyp `password` existiert in 6.6 und 6.7 |

## Befunde aus Task 0.3 für Design und Plan

1. **Wiederholte Werkzeugaufrufe:** Bei der Versandfrage rief das Modell `search_content` fünfmal mit umformulierten Fragen; das Schrittlimit von sechs griff fast. Regel für den Agenten: Ein gleicher Werkzeugaufruf wird nicht erneut ausgeführt, sondern dem Modell als bereits erfragt zurückgegeben. Höchstens zwei Inhaltssuchen je Zug.
2. **Herstellerfrage ohne Kategorie:** Das Modell fragt nach, statt `get_facets` mit einem Oberbegriff zu rufen. Prompt-Regel: Bei Fragen nach Herstellern oder Eigenschaften zuerst `get_facets` mit dem Oberbegriff rufen, dann nachfragen.
3. **Keine erfundenen Filter:** In Dialog 1 wurde „keine Vorbereitung" nicht als Filter gesetzt, sondern als Suchbegriff „Gasgrill" verwendet. In Dialog 2 wurde nur der Preis gefiltert, weil der Kunde ihn nannte. Das entspricht der Regel.
4. **Preise im Antworttext:** In Dialog 2 listete das Modell eine Preistabelle aus den Trefferdaten. Im Plugin rendert das Frontend die Karten; die Prompt-Regel wird verschärft: keine Preisangaben im Text.
5. **Antwortsprache:** Die englische Frage wurde auf Englisch beantwortet, die Rückfrage kam ebenfalls auf Englisch.
6. **Latenz:** Erster Token nach 2,3 bis 9,2 s, jeder Shop-Suchaufruf 1,4 bis 1,9 s. Das Ziel von 4 s für den ersten Token wurde auf diesem Endpoint und Modell verfehlt; auf Mittwald ist es neu zu messen.

## Freigabeempfehlung

Weiterbauen mit den Anpassungen aus den Punkten 1, 2 und 4. Aus der Embedding-Prüfung folgt ein Startwert von 0,5 für die Schwelle (`minScore`) statt 0,45. Offen bleiben die Messwerte des Mittwald-Endpunkts (Modellqualität, Latenz, Embedding-Parameter), sobald ein Key vorliegt.
