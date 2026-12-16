# Spike-Ergebnis: Function Calling an fuenf Dialogen (Task 0.3)

Modell: glm-5.4

| Frage | erwartet | aufgerufen | Schritte | erwartet erfuellt | erster Token |
|---|---|---|---|---|---|
| Ich suche einen Grill. Ich habe aber kei | search_products / get_facets | get_facets / search_products | 3 | ja | 9.2 s |
| Zeig mir Gasgrills unter 500 Euro | search_products | search_products | 2 | ja | 4.4 s |
| Was kostet der Versand nach Oesterreich? | search_content | search_content | 5 | ja | 5.0 s |
| Show me a portable grill for the balcony | search_products | get_categories / search_products | 2 | ja | 5.5 s |
| Welche Hersteller gibt es und was ist de | get_facets | - | 1 | nein | 2.3 s |
