# SymconEnergyCharts

IP-Symcon Modul (`IPSModuleStrict`, ab Symcon 8.1) fuer die Energy-Charts API des Fraunhofer ISE.

## Funktionen

| Block | Endpunkt | Variablen |
|---|---|---|
| Erzeugungsmix | `/v2/public_power` | Erzeugung gesamt, Last, Residuallast, Erneuerbaren-Anteil, JSON je Typ |
| Import/Export | `/v2/cbpf` | Netto-Import, Import gesamt, Export gesamt, JSON je Nachbar |
| Stromampel | `/v2/signal` | Ampel (-1/0/1/2), Erneuerbaren-Anteil |
| Day-Ahead-Preis | `/v2/price`, `/v2/price_next_day`, `/v2/price_current` | aktueller Preis (EUR/MWh, ct/kWh, brutto), Min/Max/Mittel heute, Kurve heute/morgen als JSON |

Praefix der Funktionen: `ECH_`

- `ECH_Update(int $InstanceID): void`
- `ECH_GetPriceCurve(int $InstanceID, string $Day): string` (`today` oder `tomorrow`; JSON-Liste `{s,e,p}` mit Unix-Start, Unix-Ende, EUR/MWh)
- `ECH_GetCheapestStart(int $InstanceID, int $DurationMinutes): int` (Unix-Startzeit des guenstigsten zusammenhaengenden Fensters)

## Hinweise

- Abruf alle 15 Minuten. Die Kurve fuer morgen wird ab 13 Uhr abgefragt, bis sie veroeffentlicht ist.
- Bei HTTP 429 wird `Retry-After` beachtet.
- Die Grenzfluss-Daten (`cbpf`) hinken der Echtzeit hinterher. Der Zeitstempel steht in `FlowsTimestamp`. Unvollstaendige Zeilen werden uebersprungen.
- Prozentwerte sind 0..100 (nicht 0..1).
- Die Serien-IDs von `public_power` und `signal` wurden nicht gegen echte Antworten geprueft. Das Modul erkennt sie ueber Namensteile. Die tatsaechlichen IDs stehen im Debug-Log der Instanz (`ApiGet`).

## Lizenz der Daten

Daten: [energy-charts.info](https://energy-charts.info), Fraunhofer ISE, CC BY 4.0. Namensnennung ist Pflicht. Preisdaten einzelner Gebotszonen koennen abweichenden Lizenzen unterliegen (siehe Feld `license` in der API-Antwort).
