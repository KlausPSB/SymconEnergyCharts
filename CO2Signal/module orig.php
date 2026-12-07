<?php
    declare(strict_types=1);
    /*
    *   @autor:     Klaus Stadler
    *
    *   https://api-portal.electricitymaps.com/subscription/sub_1ke49u418awz31tq/overview
    *   description: https://api-portal.electricitymaps.com/subscription/sub_1ke49u418awz31tq/endpoints
    *
    *   Old URL: https://api-access.electricitymaps.com/free-tier/carbon-intensity/latest?zone=CH
    *   New URL: https://api.electricitymaps.com/v4/carbon-intensity/latest?zone=CH
    *
    *   endpoints:      free-tier/power-breakdown/latest    returns: powerConsumptionBreakdown, powerProductionBreakdown, powerImportBreakdown,
    *                                                             powerExportBreakdown, fossilFreePercentage, renewablePercentage, powerConsumptionTotal,
    *                                                             powerProductionTotal, powerImportTotal, powerExportTotal 
    *                   free-tier/home-assistant            returns: carbonIntensity, fossilFuelPercentage
    *                   free-tier/zones                     returns: zones
    *
    *   2026.08.18  API base url changed
    *
    */

    // Klassendefinition
    class CO2Signal extends IPSModule {
 
        public function Create() {          // Überschreibt die interne IPS_Create($id) Funktion
            // Diese Zeile nicht löschen.
            parent::Create();
 
            $this->SendDebug(__FUNCTION__, "", 0);
            $this->RegisterPropertyString("Token", "");
            $this->RegisterPropertyString("Zone", "DE");
            $this->RegisterTimer('UpdateTimer', 0, 'CO2_UpdateActive($_IPS[\'TARGET\']);');
        }
         
        public function ApplyChanges() {    // Überschreibt die intere IPS_ApplyChanges($id) Funktion
            // Diese Zeile nicht löschen
            $this->SendDebug(__FUNCTION__, "", 0);
            parent::ApplyChanges();

            $this->SetupModule();                   // Modul initialisieren
            if (strlen($this->ReadPropertyString("Token")) <= 20) {
                $this->SetStatus(201);              // Fehler, wenn kein Token eingegeben
            } else {
                $this->SetCyclicTimerInterval();    // Timer starten
            }
            $this->SendDebug(__FUNCTION__, "strlen" . strlen($this->ReadPropertyString("Token")), 0);  
        }
 


        public function SetupModule() {
            $this->SendDebug(__FUNCTION__, ">>>", 0);
            // Define Profiles for Variables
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


            // Register Variables for the instance
            $varID = $this->RegisterVariableFloat('CO2Intesity', 'CO2Intensity', "CO2_CO2Intensity", 1);
            $varID = $this->RegisterVariableFloat('fossilFreePercentage', 'fossilFreePercentage', "CO2_Prozent", 2);
            $varID = $this->RegisterVariableFloat('renewablePercentage', 'renewablePercentage', "CO2_Prozent", 3);
            $varID = $this->RegisterVariableFloat('powerConsumptionTotal', 'powerConsumptionTotal', "CO2_GigaWatt", 5);
            $varID = $this->RegisterVariableFloat('powerProductionTotal', 'powerProductionTotal', "CO2_GigaWatt", 6);
            $varID = $this->RegisterVariableFloat('powerImportTotal', 'powerImportTotal', "CO2_GigaWatt", 8);
            $varID = $this->RegisterVariableFloat('powerExportTotal', 'powerExportTotal', "CO2_GigaWatt", 9);
            $varID = $this->RegisterVariableFloat('percentDependency', 'percentDependency', "CO2_Prozent", 10);

            $varID = $this->RegisterVariableString('powerConsumptionBreakdown', 'powerConsumptionBreakdown', "", 11);
            $varID = $this->RegisterVariableString('powerProductionBreakdown', 'powerProductionBreakdown', "", 12);
            $varID = $this->RegisterVariableString('powerImportBreakdown', 'powerImportBreakdown', "", 13);
            $varID = $this->RegisterVariableString('powerExportBreakdown', 'powerExportBreakdown', "", 14);

            $this->SendDebug(__FUNCTION__, "<<<", 0);
        }


        public function UpdateActive() {
            $this->SendDebug(__FUNCTION__, ">>>", 0);

            if ($this->GetStatus() != 102) {
                $this->LogMessage('fehlerhafter Status der Instanz: ' . $this->GetStatus(), KL_WARNING);
                if ($this->ReadPropertyString("Token") == "") {
                    $this->SetStatus(201);
                    return;
                }
            }

            $cUurlOK = true;
            curl_setopt_array($curl = curl_init(), array(
                CURLOPT_URL => 'https://api.electricitymaps.com/v4/power-breakdown/latest?zone='.$this->ReadPropertyString("Zone"),
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 5,
                CURLOPT_CUSTOMREQUEST => 'GET',
                CURLOPT_HTTPHEADER => ['auth-token:'. $this->ReadPropertyString("Token") ],
            ));
            $response = curl_exec($curl);  // returns json like string
        
            if (curl_errno($curl)) {             // handle cURL error
                $curlErrorCode = curl_error($curl);
                $this->LogMessage('cURL Error: ' . $curlErrorCode, KL_WARNING);
                // Log the error, throw an exception, or handle it as needed.
                $cUurlOK = false;
            } else {
                $httpStatusCode = curl_getinfo($curl, CURLINFO_HTTP_CODE);
                if ($httpStatusCode !== 200) {  // handle http errors
                    // Handle non-200 status codes (e.g., 404, 500) as needed.
                    $this->LogMessage('HTTP Error: ' . $httpStatusCode, KL_WARNING);
                    $cUurlOK = false;
                } else {
                    // Process the successful response.
                    $this->SendDebug(__FUNCTION__, $response, 0);
                    $json = json_decode($response, true);
                    //print_r($json);
                }
            }
        
            curl_close($curl);
            if (!$cUurlOK) return;
            
            SetValue($this->GetIDForIdent("fossilFreePercentage"), $json['fossilFreePercentage']/100);
            SetValue($this->GetIDForIdent("renewablePercentage"), $json['renewablePercentage']/100);
            SetValue($this->GetIDForIdent("powerConsumptionTotal"), $json['powerConsumptionTotal']/1000);
            SetValue($this->GetIDForIdent("powerProductionTotal"), $json['powerProductionTotal']/1000);
            SetValue($this->GetIDForIdent("powerImportTotal"), $json['powerImportTotal']/1000);
            SetValue($this->GetIDForIdent("powerExportTotal"), $json['powerExportTotal']/1000);

            SetValue($this->GetIDForIdent("powerConsumptionBreakdown"), json_encode($json['powerConsumptionBreakdown']) );
            SetValue($this->GetIDForIdent("powerProductionBreakdown"), json_encode($json['powerProductionBreakdown']) );
            SetValue($this->GetIDForIdent("powerImportBreakdown"), json_encode($json['powerImportBreakdown']) );
            SetValue($this->GetIDForIdent("powerExportBreakdown"), json_encode($json['powerExportBreakdown']) );
            
            $percentDependency = ($json['powerImportTotal'] - $json['powerExportTotal']) / $json['powerConsumptionTotal'];
            SetValue($this->GetIDForIdent("percentDependency"), $percentDependency);

            $cUurlOK = true;
            curl_setopt_array($curl = curl_init(), array(
                CURLOPT_URL => 'https://api.electricitymaps.com/v4/home-assistant?zone=' . $this->ReadPropertyString("Zone"),
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 5,
                CURLOPT_CUSTOMREQUEST => 'GET',
                CURLOPT_HTTPHEADER => ['auth-token:' . $this->ReadPropertyString("Token") ],
            ));
        
        
            $response = curl_exec($curl);  // returns json like string
        
            if (curl_errno($curl)) {             // handle cURL error
                echo 'cURL Error: ' . curl_error($curl);
                // Log the error, throw an exception, or handle it as needed.
                $cUurlOK = false;
            } else {
                $httpStatusCode = curl_getinfo($curl, CURLINFO_HTTP_CODE);
                if ($httpStatusCode !== 200) {  // handle http errors
                    // Handle non-200 status codes (e.g., 404, 500) as needed.
                    $cUurlOK = true;
                } else {
                    // Process the successful response.
                    $json = json_decode($response, true);
                    //print_r($json);
                }
            }
        
            curl_close($curl);
            if (!$cUurlOK) return;

            if ($json['data']['carbonIntensity'] > 0)
                SetValue($this->GetIDForIdent("CO2Intesity"), $json['data']['carbonIntensity']);

            $this->SetCyclicTimerInterval();
            $this->SetStatus(102);

            $this->SendDebug(__FUNCTION__, "<<<", 0);
        }
        

        protected function SetCyclicTimerInterval() {
            $this->SendDebug(__FUNCTION__, ">>>", 0);

            $next_timer = strtotime(date('Y-m-d H:00:10', strtotime('+1 hour')));
            $this->SetTimerInterval('UpdateTimer', ($next_timer - time()) * 1000); // every hour
            $this->SendDebug(__FUNCTION__, "<<< next update in " . ($next_timer-time()) . " seconds", 0);
        }

 
    }