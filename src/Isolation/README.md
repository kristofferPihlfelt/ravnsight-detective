## 10.1 Isolation Mode — hårda invarianter

Går ordagrant in i `CLAUDE.md` och i `src/Isolation/README.md`. Varje invariant har ett eget test.

| # | Invariant |
|---|---|
| **I1** | Isolation skriver **aldrig** till `active_plugins`, `template` eller `stylesheet` i databasen. Endast filteroutput i minnet ändras (`pre_option_active_plugins`, `option_template`, `option_stylesheet`). |
| **I2** | Isolation aktiveras **endast** när en giltig, ej utgången HMAC-signerad cookie finns **och** requestet tillhör en inloggad användare med `manage_options`. Vid minsta tvekan: fail-open till normalt beteende. |
| **I3** | Hård auto-expiry (default 60 min). En session överlever aldrig en utloggning. |
| **I4** | Tre oberoende kill-switches: (a) `?ravnsight_isolation=off` hanterad i mu-loadern **innan WP laddar plugins**, (b) `define('RAVNSIGHT_DISABLE_ISOLATION', true)` i wp-config, (c) att radera mu-plugin-filen. Alla tre fungerar även om resten av pluginet är trasigt. |
| **I5** | **Cache-isolering.** Isolerade requests måste sätta ett eget `WP_CACHE_KEY_SALT` så att object cache-nycklar namespacas per session. Utan detta skriver den isolerade sessionen transients och autoloaded options som riktiga besökare sedan läser. **Detta är det enskilt farligaste i hela produkten.** |
| **I6** | Isolerade requests skickar `Cache-Control: private, no-store, max-age=0` och sätter de bypass-cookies WP Rocket, LiteSpeed och Cloudflare respekterar. Kan ett cachningslager inte verifieras: **varna användaren explicit i UI innan sessionen startar**. |
| **I7** | Isolation appliceras **aldrig** på WP-Cron, REST-webhooks, `admin-ajax` från icke-sessionsanvändare, eller CLI. |
| **I8** | Varje sessionsstart och -slut loggas som `isolation.session_started` / `isolation.session_ended` med `ended_reason`. |
| **I9** | Mu-loadern är fristående. Den får inte kräva att huvudpluginet är aktivt eller ens installerat för att kunna stänga av sig själv. |
| **I10** | E2E-test: medan isolation är aktiv i browserkontext A måste ett samtidigt anonymt request i kontext B se fullständig pluginlista och normalt tema. Detta test blockerar release. |

Bakgrund: WordPress egen troubleshooting-funktion har återkommande buggrapporter där användare kommer ut ur läget med samtliga plugins avstängda på riktigt, och där aggressiva cachningslösningar ignorerar dess direktiv. Din version måste vara bevisbart bättre på exakt de punkterna.

## 10.2 Performance Detective — mät inte sönder sajten

