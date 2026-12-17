# CMS-Slot-Typen und Text-Felder (Task 2.2)

Stand: 17.12.2026, geprüft am sw67-Entwicklungsshop (Shopware 6.7.17.0, MySQL 8.4).

## Vorkommende Slot-Typen im Entwicklungsshop

`text` (7), `image` (3), `sidebar-filter` (3), `form` (3), `product-listing` (2), `category-name` (2), `category-navigation` (1), `product-name` (1), `manufacturer-logo` (1), `image-gallery` (1), `buy-box` (1), `product-description-reviews` (1), `cross-selling` (1).

## Was der Extraktor übernimmt

| Slot-Typ | Felder | Bedingung |
|---|---|---|
| `text` | `content` | nur `source = static` |
| `text-two-column` | `left`, `right` | nur `source = static` |

## Was bewusst ausgelassen wird

- **Zugeordnete Felder** (`source = mapped`), im Entwicklungsshop ausschließlich `category.description`: der Text steht nicht in der Seite, sondern in der Kategorie. Kategorien sind als eigene Quelle für Phase 2 notiert.
- **Listing-, Produkt-, Navigations-, Formular- und Bild-Slots**: keine indexierbaren Texte; Produktdaten laufen über die Werkzeuge.
- Überschriften stehen im Text-Slot als `h1`–`h6` im HTML. Jede Überschrift beginnt einen neuen Abschnitt und wird zum Metadatum des Chunks.

## Signaturen (identisch in 6.6 und 6.7)

`CmsPageEntity::getSections()`, `CmsSectionEntity::getBlocks()`, `CmsBlockEntity::getSlots()`, `CmsSlotEntity::getConfig()` und `getType()`, `setSlot()` für den Slot-Schlüssel.
