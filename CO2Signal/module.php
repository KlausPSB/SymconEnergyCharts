<?php
    declare(strict_types=1);
    /*
    *   @autor:     Klaus Stadler
    *
    *   Endpoints (Gratis-Key "Home Assistant", nur eine Zone):
    *     https://api.electricitymaps.com/v3/home-assistant?zone=DE
    *         returns: data.carbonIntensity, data.fossilFuelPercentage
    *
    *   Optional (nur mit Key, der Zugriff hat; sonst HTTP 401):
    *     https://api.electricitymaps.com/v4/power-breakdown/latest?zone=DE
    *         returns: powerConsumptionBreakdown, powerProductionBreakdown, powerImportBreakdown,
    *                  powerExportBreakdown, renewablePercentage, powerConsumptionTotal,
    *                  powerProductionTotal, powerImportTotal, powerExportTotal
    *
    *   2026.08.18  API base url changed
    *   2026.12.04  HTTP 401 seit 1.11.: power-breakdown mit HA-Key nicht mehr erlaubt.
    *               Pflicht = home-assistant (v3), power-breakdown optional (Property UsePowerBreakdown)
    */

    class CO2Signal extends IPSModule {

        public function Create() {
            parent::Create();

            $this->SendDebug(__FUNCTION__, "", 0);
            $this->RegisterPropertyString("Token", "");
            $this->RegisterPropertyString("Zone", "DE");
            $this->RegisterPropertyBoolean("UsePowerBreakdown", false);
            $this->RegisterTimer('UpdateTimer', 0, 'CO2_UpdateActive($_IPS[\'TARGET\']);');
        }

        public function ApplyChanges() {
            $this->SendDebug(__FUNCTION__, "", 0);
            parent::ApplyChanges();

            $this->SetupModule();
            if (strlen(trim($this->ReadPropertyString("Token"))) <= 20) {
                $this->SetTimerInterval('UpdateTimer', 0);
                $this->SetStatus(201);
            } else {
                $this->SetTimerInterval('UpdateTimer', 5000);   // erstes Update in 5s, danach stündlich
            }
        }

        public function SetupModule() {
            $this->SendDebug(__FUNCTION__, ">>>", 0);

            if (!IPS_VariableProfileExists('CO2_CO2Intensity')) {
                IPS_CreateVariableProfile('CO2_CO2Intensity', 2);
                IPS_SetVariableProfileDigits('CO2_CO2Intensity', 2);
                IPS_SetVariableProfileValues('CO2_CO2Intensity', 0, 1000, 1);
                IPS_SetVariableProfileText("CO2_CO2Intensity", "", " gCO2/kWh");
            }
            if (!IPS_VariableProfileExists('CO2_GigaWatt')) {
                IPS_CreateVariableProfile('CO2_GigaWatt', 2);
                IPS_SetVariableProfileDigits('CO2_GigaWatt', 2);
                IPS_SetVariableProfileValues('CO2_GigaWatt', 0, 100, 1);
                IPS_SetVariableProfileText("CO2_GigaWatt", "", " GW");
            }
            if (!IPS_VariableProfileExists('CO2_Prozent')) {
                IPS_CreateVariableProfile('CO2_Prozent', 2);
                IPS_SetVariableProfileDigits('CO2_Prozent', 2);
                IPS_SetVariableProfileValues('CO2_Prozent', 0, 1, 1);
                IPS_SetVariableProfileText("CO2_Prozent", "", " %");
            }

            // Immer vorhanden (Ident 'CO2Intesity' bewusst unverändert)
            $this->RegisterVariableFloat('CO2Intesity', 'CO2Intensity', "CO2_CO2Intensity", 1);
            $this->RegisterVariableFloat('fossilFreePercentage', 'fossilFreePercentage', "CO2_Prozent", 2);

            // Nur mit Zugriff auf power-breakdown
            if ($this->ReadPropertyBoolean("UsePowerBreakdown")) {
                $this->RegisterVariableFloat('renewablePercentage', 'renewablePercentage', "CO2_Prozent", 3);
                $this->RegisterVariableFloat('powerConsumptionTotal', 'powerConsumptionTotal', "CO2_GigaWatt", 5);
                $this->RegisterVariableFloat('powerProductionTotal', 'powerProductionTotal', "CO2_GigaWatt", 6);
                $this->RegisterVariableFloat('powerImportTotal', 'powerImportTotal', "CO2_GigaWatt", 8);
                $this->RegisterVariableFloat('powerExportTotal', 'powerExportTotal', "CO2_GigaWatt", 9);
                $this->RegisterVariableFloat('percentDependency', 'percentDependency', "CO2_Prozent", 10);

                $this->RegisterVariableString('powerConsumptionBreakdown', 'powerConsumptionBreakdown', "", 11);
                $this->RegisterVariableString('powerProductionBreakdown', 'powerProductionBreakdown', "", 12);
                $this->RegisterVariableString('powerImportBreakdown', 'powerImportBreakdown', "", 13);
                $this->RegisterVariableString('powerExportBreakdown', 'powerExportBreakdown', "", 14);
            }

            $this->SendDebug(__FUNCTION__, "<<<", 0);
        }

        public function UpdateActive() {
            $this->SendDebug(__FUNCTION__, ">>>", 0);

            if (strlen(trim($this->ReadPropertyString("Token"))) <= 20) {
                $this->SetStatus(201);
                return;
            }

            $zone = urlencode($this->ReadPropertyString("Zone"));

            // Pflicht: home-assistant
            $ha = $this->ApiGet('https://api.electricitymaps.com/v3/home-assistant?zone=' . $zone);
            if ($ha === null) {
                $this->SetStatus(202);              // in module.json als Status definieren
                $this->SetCyclicTimerInterval();    // Retry zur nächsten vollen Stunde
                return;
            }

            if (($ha['data']['carbonIntensity'] ?? 0) > 0) {
                SetValue($this->GetIDForIdent("CO2Intesity"), (float)$ha['data']['carbonIntensity']);
            }
            if (isset($ha['data']['fossilFuelPercentage'])) {
                SetValue($this->GetIDForIdent("fossilFreePercentage"), 1 - (float)$ha['data']['fossilFuelPercentage'] / 100);
            }

            // Optional: power-breakdown
            if ($this->ReadPropertyBoolean("UsePowerBreakdown")) {
                $pb = $this->ApiGet('https://api.electricitymaps.com/v4/power-breakdown/latest?zone=' . $zone);
                if ($pb !== null) {
                    $this->UpdatePowerBreakdown($pb);
                }
            }

            $this->SetCyclicTimerInterval();
            $this->SetStatus(102);
            $this->SendDebug(__FUNCTION__, "<<<", 0);
        }

        private function UpdatePowerBreakdown(array $pb) {
            SetValue($this->GetIDForIdent("renewablePercentage"), ($pb['renewablePercentage'] ?? 0) / 100);
            SetValue($this->GetIDForIdent("powerConsumptionTotal"), ($pb['powerConsumptionTotal'] ?? 0) / 1000);
            SetValue($this->GetIDForIdent("powerProductionTotal"), ($pb['powerProductionTotal'] ?? 0) / 1000);
            SetValue($this->GetIDForIdent("powerImportTotal"), ($pb['powerImportTotal'] ?? 0) / 1000);
            SetValue($this->GetIDForIdent("powerExportTotal"), ($pb['powerExportTotal'] ?? 0) / 1000);

            SetValue($this->GetIDForIdent("powerConsumptionBreakdown"), json_encode($pb['powerConsumptionBreakdown'] ?? []));
            SetValue($this->GetIDForIdent("powerProductionBreakdown"), json_encode($pb['powerProductionBreakdown'] ?? []));
            SetValue($this->GetIDForIdent("powerImportBreakdown"), json_encode($pb['powerImportBreakdown'] ?? []));
            SetValue($this->GetIDForIdent("powerExportBreakdown"), json_encode($pb['powerExportBreakdown'] ?? []));

            if (($pb['powerConsumptionTotal'] ?? 0) > 0) {
                SetValue($this->GetIDForIdent("percentDependency"),
                    ($pb['powerImportTotal'] - $pb['powerExportTotal']) / $pb['powerConsumptionTotal']);
            }
        }

        private function ApiGet(string $url): ?array {
            $curl = curl_init($url);
            curl_setopt_array($curl, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 10,
                CURLOPT_HTTPHEADER => ['auth-token: ' . trim($this->ReadPropertyString("Token"))],
            ]);
            $response = curl_exec($curl);
            $err  = curl_error($curl);
            $code = curl_getinfo($curl, CURLINFO_HTTP_CODE);
            curl_close($curl);

            if ($response === false) {
                $this->LogMessage('cURL Error: ' . $err, KL_WARNING);
                return null;
            }
            if ($code !== 200) {
                $this->SendDebug(__FUNCTION__, "HTTP $code $url: $response", 0);
                $this->LogMessage("HTTP Error $code: $url", KL_WARNING);
                return null;
            }
            $json = json_decode($response, true);
            if (!is_array($json)) {
                $this->LogMessage("Ungültige JSON-Antwort: $url", KL_WARNING);
                return null;
            }
            $this->SendDebug(__FUNCTION__, $response, 0);
            return $json;
        }

        protected function SetCyclicTimerInterval() {
            $this->SendDebug(__FUNCTION__, ">>>", 0);

            $next_timer = strtotime(date('Y-m-d H:00:10', strtotime('+1 hour')));
            $this->SetTimerInterval('UpdateTimer', ($next_timer - time()) * 1000);
            $this->SendDebug(__FUNCTION__, "<<< next update in " . ($next_timer - time()) . " seconds", 0);
        }
    }