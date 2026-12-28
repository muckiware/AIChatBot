# Einstellungen (Task 5.1)

## Präfix der Konfiguration: `AiChatPlugin.config.`

Shopware speichert die Werte aus `config.xml` unter `<Plugin-Name>.config.<Feldname>`. Der
Plugin-Name ist der kurze Klassenname der Plugin-Klasse (`AiChat\AiChatPlugin` → `AiChatPlugin`),
nicht der PHP-Namespace (`AiChat`). Vor Task 5.1 lasen alle Stellen unter `AiChat.config.`; damit
hätten sie die Werte aus der Administration nie gesehen. Seit Task 5.1 lesen alle Stellen unter
`AiChatPlugin.config.` (Code, Tests, `docs/tools.md`, `docs/indexing.md`).

Nachweis in `vendor/shopware` (Zeilen aus 6.7.17 = Projekt `sw67`, 6.6.10 = Projekt `sw66`):

| Schritt | 6.7 | 6.6 |
|---|---|---|
| Name des Bundles = kurzer Klassenname: `Bundle::getName()` → `parseClassName()` (`substr(static::class, $pos + 1)`); `Shopware\Core\Framework\Bundle` erbt davon, ohne zu überschreiben | `vendor/symfony/http-kernel/Bundle/Bundle.php:112`, `:146-150`; `vendor/shopware/core/Framework/Bundle.php:33` | gleiche Zeilen `:112`, `:146-150`; `vendor/shopware/core/Framework/Bundle.php:32` |
| Standardwerte beim Installieren/Update: `SystemConfigService::savePluginConfiguration()` mit Präfix `$bundle->getName() . '.config.'` | `core/System/SystemConfig/SystemConfigService.php:356-365` (Präfix `:364`) | `core/System/SystemConfig/SystemConfigService.php:372-383` (Präfix `:380`) |
| Löschen bei Deinstallation: `deleteExtensionConfiguration()` mit `$extensionName . '.config.'` | `SystemConfigService.php:404-406` | `SystemConfigService.php:421-423` |
| Administration: Die Seite der Plugin-Konfiguration fragt die Domain `` `${this.namespace}.config` `` ab (`namespace` = technischer Name der Erweiterung) und ist je Sales Channel umschaltbar (`sales-channel-switchable`) | `administration/Resources/app/administration/src/module/sw-extension/page/sw-extension-config/index.ts:48-49`, `sw-extension-config.html.twig:54` | `…/sw-extension-config/index.ts:54-55`, `sw-extension-config.html.twig:53` |
| Domain → Schema: `ConfigurationService` zerlegt die Domain (`/^([\w-]+)\.?([\w-]*)$/`), sucht das Bundle mit `getName() === <Teil 1>` und setzt die Feldnamen als `rtrim($domain, '.') . '.' . name` | `core/System/SystemConfig/Service/ConfigurationService.php:28`, `:54-71`, `:95`, `:232-235` | `core/System/SystemConfig/Service/ConfigurationService.php:44-60`, `:70`, `:132-135` |
| Speichern: `SystemConfigController::saveConfiguration()`/`batchSaveConfiguration()` übernimmt die vollen Schlüssel aus dem Admin und ruft `setMultiple($kvs, $salesChannelId)` | `core/System/SystemConfig/Api/SystemConfigController.php:131-148`, `:160-180` | `core/System/SystemConfig/Api/SystemConfigController.php:81-89`, `:95-108` |

Ergebnis: in beiden Versionen `AiChatPlugin.config.<Feldname>`, je Sales Channel
(`system_config.sales_channel_id`); ohne Wert für den Sales Channel gilt der globale Wert, den
`savePluginConfiguration()` aus den `defaultValue` von `config.xml` anlegt.

## `config.xml`

`src/Resources/config/config.xml`, nur `<card>` auf oberster Ebene (6.6 kennt keine `<tab>`,
`config.xsd` 6.6 `:3-7`, 6.7 `:3-8`). Feldtyp `password` gibt es in beiden Versionen
(`config.xsd` 6.6 `:44`, 6.7 `:55`).

Ein eigenes Element `salesChannelAware` gibt es in der `config.xsd` nicht: Jedes Feld einer
Plugin-Konfiguration ist im Admin je Sales Channel einstellbar (siehe Tabelle oben,
`sales-channel-switchable`).

**Beschriftungen:** stehen als `<label>`/`<helpText>`/`<placeholder>` mit `lang="de-DE"` direkt in
`config.xml`, wie in den Core-Konfigurationen (z. B. `core/System/Resources/config/openAiProductExport.xml`).
Die Administration übersetzt diese Texte nicht über Snippet-Schlüssel, sondern wählt nur die Sprache
aus dem Objekt (`getInlineSnippet`, `src/app/mixin/sw-inline-snippet.mixin.ts` 6.7 `:26-46`, 6.6 `:24`;
Aufruf in `sw-system-config/index.js` 6.7 `:477-478`, 6.6 `:255-256`). Ein Snippet-Schlüssel in
`config.xml` erschiene im Admin wörtlich, darum gibt es für die Konfiguration keine Snippet-Dateien.

| Karte | Feld | Typ | Standard | Gelesen von |
|---|---|---|---|---|
| Endpunkt | `llmBaseUrl` | url | – | `AiChatSettingsProvider`, `EmbeddingConfigProvider` (beide über `EndpointUrl`) |
| | `llmApiKey` | password | – | `AiChatSettingsProvider`, `EmbeddingConfigProvider` |
| | `llmModel` | text | – | `AiChatSettingsProvider` |
| | `embeddingModel` | text | `bge-m3` | `EmbeddingConfigProvider` |
| | `embeddingDimensions` | int | 1024 | `EmbeddingConfigProvider` |
| | `embeddingBatchSize` | int | 16 | `EmbeddingConfigProvider` |
| Verhalten | `systemPrompt` | textarea | – | `AiChatSettingsProvider` |
| | `addressForm` | single-select (`sie` „Sie“, `du` „Du“) | `sie` | `AiChatSettingsProvider` (seit Task 5.5) |
| | `contactUrl` | text (siehe unten) | – (leer) | `AiChatSettingsProvider` (seit Task 5.6a) |
| | `temperature` | float | 0,2 | `AiChatSettingsProvider` |
| | `maxSteps` | int | 6 | `AiChatSettingsProvider` |
| | `timeBudgetSeconds` | int | 30 | `AiChatSettingsProvider` |
| | `dailyTokenBudget` | int | 200000 | `AiChatSettingsProvider` |
| | `categoryMapping` | textarea (JSON) | – | `GetCategoriesTool` |
| Index | `topK` | int | 5 | `ContentSearchSettingsProvider` (1–20) |
| | `minScore` | float | 0,5 | `ContentSearchSettingsProvider` (0–1) |
| | `fallbackLanguageIds` | text (JSON-Liste) | – (System-Standardsprache) | `ContentSearchSettingsProvider` |
| Betrieb | `enabled` | bool | falsch | `AiChatSettingsProvider` |
| | `rateLimitPerMinute` | int | 10 (bis Task 5.6b: 25) | `AiChatSettingsProvider` → Route (`RateLimiter::isAllowedForSalesChannel()`, seit Task 5.6a) |
| | `consentRequired` | bool | falsch | `AiChatSettingsProvider` |
| | `logMessages` | bool | falsch | `ChatLogger` |
| | `retentionDays` | int | 30 | `RetentionCleaner` |
| | `dropDataOnUninstall` | bool | falsch | `AiChatSettingsProvider` |

## `AiChatSettings` (`AiChatSettingsProvider::forSalesChannel()`)

Liest jeden Wert mit `SystemConfigService::get(<Präfix><Feld>, $salesChannelId)` und prüft ihn:

| Feld | Zulässig | Sonst |
|---|---|---|
| `enabled`, `consentRequired`, `dropDataOnUninstall` | `true` (auch `1`/`'1'`) | falsch |
| `llmBaseUrl` | Endpunkt-Regel (`EndpointUrl::normalize()`, siehe unten); Leerraum und Schrägstrich am Ende entfallen | `''` = nicht konfiguriert (`isConfigured()` falsch) |
| `llmApiKey` | jede Zeichenkette, unverändert | `''` |
| `llmModel`, `systemPrompt` | Zeichenkette, getrimmt | `''` (beim Prompt: der eingebaute gilt) |
| `temperature` | Zahl 0–2 (auch Zahl-String) | 0,2 |
| `maxSteps` | ganze Zahl 1–10 | 6 |
| `timeBudgetSeconds` | ganze Zahl ≥ 1 | 30 |
| `dailyTokenBudget` | ganze Zahl ≥ 0 (0 = kein Tagesbudget, wie `BudgetGuard`) | 200000 |
| `rateLimitPerMinute` | ganze Zahl ≥ 0 (0 = kein Limit je Sales Channel) | 10 |
| `addressForm` | `'sie'` oder `'du'` (getrimmt, Groß-/Kleinschreibung egal) → Enum `AddressForm` (`AddressForm::fromConfig()`) | `AddressForm::Sie` |
| `contactUrl` | `ContactUrl::normalize()`: getrimmt; `https://`/`http://` mit Host (`FILTER_VALIDATE_URL`) oder `mailto:<…@…>` | `''` = kein Kontaktweg |

**Anrede (`addressForm`, seit Task 5.5):** wirkt auf drei Stellen:

- Prompt: Regel 11 der Vorlagen (Platzhalter `{{address_form}}`, siehe `docs/tools.md`, Abschnitt Prompt).
- Meldungen der `error`-Ereignisse: `AgentErrorCode::message(language, addressForm)` liefert für `de*`
  die Du- oder Sie-Fassung (`*_DE_DU`/`*_DE_SIE`; `DISABLED` hat keine Anrede, eine Fassung), Englisch
  ist für beide gleich. Route (`reject`), `ChatTurnRunner` und `AgentLoop` (über `AgentRequest::$addressForm`)
  geben die Anrede weiter.
- Widget: Die Texte mit Anrede `intro`, `consentText`, `inputLabel`, `inputPlaceholder`, `you` und
  `errorGeneric` stehen als `aichat.<text>.du` und `aichat.<text>.sie` in beiden Snippet-Dateien; die
  Vorlage `aichat.html.twig` wählt mit der Twig-Funktion `aichat_address_form(context)`. Die Optionen
  des Widgets (`data-aichat-options`) enthalten die Anrede nicht. Die Status-Texte (`statusTimeLimit`,
  `statusStepLimit`, `statusNoResults`) und die übrigen Texte haben keine Anrede.

**Kontaktweg (`contactUrl`, seit Task 5.6a):** Befund der End-to-End-Prüfung (`docs/e2e-checklist.md`,
Prüfung 6): Ohne Angabe erfand das Modell Kontaktlinks wie `https://www.shop.de/kontakt` oder
`mailto:service@shop.de`. Das Feld nimmt eine Kontaktseite oder eine E-Mail-Adresse in der Form
`mailto:…` auf. Wirkung im Prompt (`docs/tools.md`, Abschnitt Prompt): gesetzt → Zeile
„Kontaktweg des Shops: …“ im Abschnitt der Shop-Hinweise und Regel 12 „nur diesen Kontaktweg nennen“;
leer → Regel 12, keinen Kontaktweg, keine E-Mail-Adresse und keinen Link zu erfinden.

Feldtyp `text` statt `url` (Abweichung vom Auftrag): Das Admin-Feld `url` (`sw-url-field`, 6.6
`sw-url-field-deprecated/index.js:7-10, 79-83, 195`; 6.7 `mt-url-field`) setzt immer `http://` oder
`https://` vor den Wert, aus `mailto:…` würde `https://mailto:…`. Darum prüft das Plugin selbst
(`ContactUrl`); andere Werte gelten als nicht gesetzt.

API-Schlüssel: privat, nur über `llmApiKey()` lesbar; kein `__toString`, in `var_dump`/`print_r`
maskiert (`__debugInfo`), nicht in `json_encode`, im Konstruktor `#[\SensitiveParameter]` (erscheint
nicht in Stack-Traces). Aufrufer dürfen ihn nicht loggen oder in Ausnahmen schreiben.

## Endpunkt-Regel (`EndpointUrl`, seit Task 5.2)

`AiChat\Service\Settings\EndpointUrl::normalize(mixed $value): string` gilt für Chat
(`AiChatSettingsProvider`) und Embeddings (`EmbeddingConfigProvider`):

- Leerraum am Rand und Schrägstriche am Ende entfallen; die URL muss `FILTER_VALIDATE_URL` bestehen
  und einen Host haben.
- `https://` ist immer zulässig.
- `http://` nur für lokale Hosts: `localhost`, `127.0.0.1`, `host.docker.internal`, `::1`
  (in der URL `http://[::1]:…`). Groß-/Kleinschreibung von Schema und Host zählt nicht.
- Alles andere ergibt `''`: Der Bot gilt als nicht konfiguriert, der Embedding-Provider wirft
  `DomainException` (`Kein Embedding-Endpoint konfiguriert`).

## Consent-Eintrag (seit Task 5.2)

`AiChat\Storefront\Cookie\AiChatCookieProvider` dekoriert
`Shopware\Storefront\Framework\Cookie\CookieProviderInterface` (`services.xml`,
`decoration-on-invalid="ignore"` für Shops ohne Storefront) und hängt an die Gruppe
`cookie.groupComfortFeatures` den Eintrag:

```php
['snippet_name' => 'aiChat.cookie.name', 'snippet_description' => 'aiChat.cookie.description', 'cookie' => 'aichat', 'value' => '1']
```

Ohne `expiration` endet das Cookie mit der Browser-Sitzung (Schema im Interface). Die Snippets stehen
in `src/Resources/snippet/de-DE/storefront.de-DE.json` und `en-GB/storefront.en-GB.json`; Shopware
lädt sie über `SnippetFileLoader` (Muster `<name>.<locale>.json` unter `Resources/snippet`).

Herleitung (warum ein Decorator):

Eine `cookie.xml` für Plugins gibt es weder in 6.6 noch in 6.7 (keine Datei und kein XSD in
`vendor/shopware`). Plugins melden Cookies so an:

- 6.6: Decorator von `Shopware\Storefront\Framework\Cookie\CookieProviderInterface`
  (Array-Format: `storefront/Framework/Cookie/CookieProvider.php:90-110`, Gruppe
  `cookie.groupComfortFeatures` `:52`).
- 6.7: neues `Shopware\Core\Content\Cookie\Event\CookieGroupCollectEvent`
  (`core/Content/Cookie/Service/CookieProvider.php:69`, Gruppe `SNIPPET_NAME_COOKIE_GROUP_COMFORT_FEATURES`
  `:32`); der Decorator aus 6.6 ist deprecated (Entfernung 6.9), wird aber noch umgewandelt (`:58-61`,
  `convertLegacyCookies()` `:220`).

Entscheidung (Henry, Task 5.2): Decorator, weil er in beiden Versionen wirkt. Vor Unterstützung
von 6.9 auf `CookieGroupCollectEvent` umstellen.
