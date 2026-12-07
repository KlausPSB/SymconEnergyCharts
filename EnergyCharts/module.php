<?php

declare(strict_types=1);

/*
 * Energy-Charts (Fraunhofer ISE) fuer IP-Symcon, IPSModuleStrict
 * Daten: energy-charts.info, CC BY 4.0
 *
 * Endpunkte (API v2, Rate-Limit beachten: HTTP 429 + Retry-After):
 *   /v2/public_power  Erzeugung je Typ (MW)
 *   /v2/cbpf          physische Grenzflüsse (GW, + Import / - Export)
 *   /v2/signal        Anteil Erneuerbare an der Last + Ampel
 *   /v2/price, /v2/price_next_day, /v2/price_current   Day-Ahead (EUR/MWh)
 */
class EnergyCharts extends IPSModuleStrict
{
    private const API = 'https://api.energy-charts.info';
    private int $retryAfter = 0;

    public function Create(): void
    {
        parent::Create();
        $this->RegisterPropertyString('Country', 'de');
        $this->RegisterPropertyString('BiddingZone', 'DE-LU');
        $this->RegisterPropertyBoolean('UseMix', true);
        $this->RegisterPropertyBoolean('UseFlows', true);
        $this->RegisterPropertyBoolean('UseSignal', true);
        $this->RegisterPropertyBoolean('UsePrice', true);
        $this->RegisterPropertyFloat('SurchargeCt', 0.0);
        $this->RegisterPropertyFloat('VatPercent', 19.0);
        $this->RegisterAttributeString('TodayDate', '');
        $this->RegisterAttributeString('TomorrowDate', '');
        $this->RegisterTimer('UpdateTimer', 0, 'ECH_Update($_IPS["TARGET"]);');
    }

    public function ApplyChanges(): void
    {
        parent::ApplyChanges();
        $this->CreateProfiles();

        if ($this->ReadPropertyBoolean('UseMix')) {
            $this->RegisterVariableFloat('GenerationTotal', 'Erzeugung gesamt', 'ECH.GW', 10);
            $this->RegisterVariableFloat('Load', 'Last', 'ECH.GW', 11);
            $this->RegisterVariableFloat('ResidualLoad', 'Residuallast', 'ECH.GW', 12);
            $this->RegisterVariableFloat('RenewableShareLoad', 'Erneuerbaren-Anteil an der Last', 'ECH.Percent', 13);
            $this->RegisterVariableString('MixJSON', 'Erzeugung je Typ (JSON)', '', 14);
            $this->RegisterVariableInteger('MixTimestamp', 'Mix Zeitstempel', '~UnixTimestamp', 15);
        }
        if ($this->ReadPropertyBoolean('UseFlows')) {
            $this->RegisterVariableFloat('NetImport', 'Netto-Import (+Import / -Export)', 'ECH.GW', 20);
            $this->RegisterVariableFloat('ImportTotal', 'Import gesamt', 'ECH.GW', 21);
            $this->RegisterVariableFloat('ExportTotal', 'Export gesamt', 'ECH.GW', 22);
            $this->RegisterVariableFloat('NetImportShare', 'Netto-Import / Last', 'ECH.Percent', 23);
            $this->RegisterVariableString('FlowsJSON', 'Grenzfluesse je Nachbar (JSON)', '', 24);
            $this->RegisterVariableInteger('FlowsTimestamp', 'Fluesse Zeitstempel', '~UnixTimestamp', 25);
        }
        if ($this->ReadPropertyBoolean('UseSignal')) {
            $this->RegisterVariableInteger('TrafficSignal', 'Stromampel', 'ECH.Signal', 30);
            $this->RegisterVariableFloat('SignalRenewableShare', 'Stromampel Erneuerbaren-Anteil', 'ECH.Percent', 31);
        }
        if ($this->ReadPropertyBoolean('UsePrice')) {
            $this->RegisterVariableFloat('PriceEURMWh', 'Day-Ahead-Preis aktuell', 'ECH.EURMWh', 40);
            $this->RegisterVariableFloat('PriceCt', 'Day-Ahead-Preis aktuell (ct/kWh)', 'ECH.CtKWh', 41);
            $this->RegisterVariableFloat('PriceGross', 'Preis inkl. Aufschlag und MwSt', 'ECH.CtKWh', 42);
            $this->RegisterVariableInteger('PriceValidUntil', 'Preis gueltig bis', '~UnixTimestamp', 43);
            $this->RegisterVariableFloat('PriceMinToday', 'Preis heute min', 'ECH.CtKWh', 44);
            $this->RegisterVariableFloat('PriceMaxToday', 'Preis heute max', 'ECH.CtKWh', 45);
            $this->RegisterVariableFloat('PriceAvgToday', 'Preis heute Mittel', 'ECH.CtKWh', 46);
            $this->RegisterVariableString('PriceCurveToday', 'Preiskurve heute (JSON)', '', 47);
            $this->RegisterVariableString('PriceCurveTomorrow', 'Preiskurve morgen (JSON)', '', 48);
        }

        $any = $this->ReadPropertyBoolean('UseMix') || $this->ReadPropertyBoolean('UseFlows')
            || $this->ReadPropertyBoolean('UseSignal') || $this->ReadPropertyBoolean('UsePrice');
        if (!$any) {
            $this->SetTimerInterval('UpdateTimer', 0);
            $this->SetStatus(104);
            return;
        }
        if (IPS_GetKernelRunlevel() === KR_READY) {
            $this->SetTimerInterval('UpdateTimer', 3000);
        }
    }

    public function Update(): void
    {
        $this->retryAfter = 0;
        $any = false;
        $ok = false;
        $steps = [['UseMix', 'UpdateMix'], ['UseFlows', 'UpdateFlows'], ['UseSignal', 'UpdateSignal'], ['UsePrice', 'UpdatePrice']];
        foreach ($steps as [$prop, $fn]) {
            if (!$this->ReadPropertyBoolean($prop)) {
                continue;
            }
            $any = true;
            try {
                $r = $this->$fn();
            } catch (Throwable $e) {
                $this->SendDebug($fn, 'Exception: ' . $e->getMessage(), 0);
                $r = false;
            }
            $this->SendDebug($fn, $r ? 'OK' : 'FEHLER', 0);
            $ok = $ok || $r;
        }
        $this->SetStatus(!$any ? 104 : ($ok ? 102 : 202));
        $this->ScheduleNext();
    }

    public function GetPriceCurve(string $Day): string
    {
        return $this->curveVar($Day === 'tomorrow' ? 'PriceCurveTomorrow' : 'PriceCurveToday');
    }

    public function GetCheapestStart(int $DurationMinutes): int
    {
        if ($DurationMinutes <= 0) {
            return 0;
        }
        $now = time();
        $all = array_merge($this->decodeCurve($this->curveVar('PriceCurveToday')), $this->decodeCurve($this->curveVar('PriceCurveTomorrow')));
        usort($all, fn($a, $b) => $a['s'] <=> $b['s']);
        $all = array_values(array_filter($all, fn($x) => $x['e'] > $now));
        $need = $DurationMinutes * 60;
        $n = count($all);
        $best = null;
        $bestStart = 0;
        for ($i = 0; $i < $n; $i++) {
            $sum = 0.0;
            $covered = 0;
            $ok = false;
            for ($j = $i; $j < $n; $j++) {
                if ($j > $i && $all[$j]['s'] !== $all[$j - 1]['e']) {
                    break;
                }
                $take = min($all[$j]['e'] - $all[$j]['s'], $need - $covered);
                $sum += $all[$j]['p'] * $take;
                $covered += $take;
                if ($covered >= $need) {
                    $ok = true;
                    break;
                }
            }
            if ($ok && ($best === null || $sum / $need < $best)) {
                $best = $sum / $need;
                $bestStart = max($all[$i]['s'], $now);
            }
        }
        return $bestStart;
    }

    private function UpdateMix(): bool
    {
        $j = $this->ApiGet('/v2/public_power', ['country' => $this->ReadPropertyString('Country')]);
        $row = $j ? $this->latestRow($j, false) : null;
        if ($row === null) {
            return false;
        }
        $f = $this->unitFactor((string) ($j['unit'] ?? 'MW'));
        $gen = 0.0;
        $load = null;
        $resid = null;
        $share = null;
        foreach ($row['values'] as $id => $v) {
            $v = (float) $v;
            $k = strtolower((string) $id);
            if (str_contains($k, 'share')) {
                if (str_contains($k, 'load') && str_contains($k, 'renew')) {
                    $share = $v;
                }
            } elseif (str_contains($k, 'residual')) {
                $resid = $v * $f;
            } elseif ($k === 'load') {
                $load = $v * $f;
            } elseif (!str_contains($k, 'cross') && !str_contains($k, 'trading') && !str_contains($k, 'import') && !str_contains($k, 'export') && $v > 0) {
                $gen += $v * $f;
            }
        }
        $this->SetValue('GenerationTotal', $gen);
        if ($load !== null) {
            $this->SetValue('Load', $load);
        }
        if ($resid !== null) {
            $this->SetValue('ResidualLoad', $resid);
        }
        if ($share !== null) {
            $this->SetValue('RenewableShareLoad', $share);
        }
        $this->SetValue('MixJSON', json_encode(['timestamp' => $row['ts'], 'unit' => $j['unit'] ?? 'MW', 'values' => $row['values']]));
        $this->SetValue('MixTimestamp', $row['ts']);
        return true;
    }

    private function UpdateFlows(): bool
    {
        $j = $this->ApiGet('/v2/cbpf', ['country' => $this->ReadPropertyString('Country')]);
        $row = $j ? $this->latestRow($j, true) : null;
        if ($row === null) {
            return false;
        }
        $f = $this->unitFactor((string) ($j['unit'] ?? 'GW'));
        $imp = 0.0;
        $exp = 0.0;
        $sum = null;
        foreach ($row['values'] as $id => $v) {
            $v = (float) $v * $f;
            if ($id === 'sum') {
                $sum = $v;
            } elseif ($v > 0) {
                $imp += $v;
            } else {
                $exp += -$v;
            }
        }
        $net = $sum ?? ($imp - $exp);
        $this->SetValue('NetImport', $net);
        $this->SetValue('ImportTotal', $imp);
        $this->SetValue('ExportTotal', $exp);
        $loadId = @$this->GetIDForIdent('Load');
        $load = $loadId ? (float) GetValue($loadId) : 0.0;
        if ($load > 0) {
            $this->SetValue('NetImportShare', $net / $load * 100);
        }
        $this->SetValue('FlowsJSON', json_encode(['timestamp' => $row['ts'], 'unit' => $j['unit'] ?? 'GW', 'values' => $row['values']]));
        $this->SetValue('FlowsTimestamp', $row['ts']);
        return true;
    }

    private function UpdateSignal(): bool
    {
        $j = $this->ApiGet('/v2/signal', ['country' => $this->ReadPropertyString('Country')]);
        $row = $j ? $this->latestRow($j, false) : null;
        if ($row === null) {
            return false;
        }
        foreach ($row['values'] as $id => $v) {
            $k = strtolower((string) $id);
            if (str_contains($k, 'signal')) {
                $this->SetValue('TrafficSignal', (int) $v);
            } elseif (str_contains($k, 'share')) {
                $this->SetValue('SignalRenewableShare', (float) $v);
            }
        }
        return true;
    }

    private function UpdatePrice(): bool
    {
        $bzn = $this->ReadPropertyString('BiddingZone');
        $now = time();
        $today = date('Y-m-d', $now);
        $tomorrow = date('Y-m-d', strtotime('tomorrow', $now));
        $curveToday = $this->decodeCurve($this->curveVar('PriceCurveToday'));
        $curveTomorrow = $this->decodeCurve($this->curveVar('PriceCurveTomorrow'));

        if ($this->ReadAttributeString('TodayDate') !== $today || !$curveToday) {
            if ($this->ReadAttributeString('TomorrowDate') === $today && $curveTomorrow) {
                $curveToday = $curveTomorrow;
                $curveTomorrow = [];
                $this->SetValue('PriceCurveToday', json_encode($curveToday));
                $this->SetValue('PriceCurveTomorrow', '[]');
                $this->WriteAttributeString('TodayDate', $today);
                $this->WriteAttributeString('TomorrowDate', '');
            } else {
                $j = $this->ApiGet('/v2/price', ['bzn' => $bzn, 'start' => $today]);
                $c = $j ? $this->parseCurve($j) : [];
                if ($c) {
                    $curveToday = $c;
                    $this->SetValue('PriceCurveToday', json_encode($c));
                    $this->WriteAttributeString('TodayDate', $today);
                }
            }
        }

        if ($this->ReadAttributeString('TomorrowDate') !== $tomorrow && (int) date('G', $now) >= 13) {
            $j = $this->ApiGet('/v2/price_next_day', ['bzn' => $bzn]);
            $c = $j ? $this->parseCurve($j) : [];
            $delivery = (string) ($j['attributes']['delivery_date'] ?? $tomorrow);
            if ($c && $delivery === $tomorrow) {
                $this->SetValue('PriceCurveTomorrow', json_encode($c));
                $this->WriteAttributeString('TomorrowDate', $tomorrow);
            }
        }

        $entry = $this->findEntry($curveToday, $now);
        if ($entry === null) {
            $j = $this->ApiGet('/v2/price_current', ['bzn' => $bzn]);
            $c = $j ? $this->parseCurve($j) : [];
            $entry = $c[0] ?? null;
            if ($entry !== null && isset($j['attributes']['valid_until'])) {
                $until = strtotime((string) $j['attributes']['valid_until']);
                if ($until !== false) {
                    $entry['e'] = $until;
                }
            }
        }
        if ($entry === null) {
            return false;
        }

        $ct = $entry['p'] / 10;
        $gross = ($ct + $this->ReadPropertyFloat('SurchargeCt')) * (1 + $this->ReadPropertyFloat('VatPercent') / 100);
        $this->SetValue('PriceEURMWh', (float) $entry['p']);
        $this->SetValue('PriceCt', round($ct, 3));
        $this->SetValue('PriceGross', round($gross, 3));
        $this->SetValue('PriceValidUntil', (int) $entry['e']);
        if ($curveToday) {
            $p = array_column($curveToday, 'p');
            $this->SetValue('PriceMinToday', min($p) / 10);
            $this->SetValue('PriceMaxToday', max($p) / 10);
            $this->SetValue('PriceAvgToday', array_sum($p) / count($p) / 10);
        }
        return true;
    }

    private function ApiGet(string $path, array $query = []): ?array
    {
        $url = self::API . $path . ($query ? '?' . http_build_query($query) : '');
        $retry = 0;
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_HTTPHEADER => ['Accept: application/json', 'User-Agent: SymconEnergyCharts/1.0'],
            CURLOPT_HEADERFUNCTION => function ($c, string $h) use (&$retry) {
                if (stripos($h, 'retry-after:') === 0) {
                    $retry = (int) trim(substr($h, 12));
                }
                return strlen($h);
            },
        ]);
        $body = curl_exec($ch);
        $err = curl_error($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($body === false) {
            $this->SendDebug('ApiGet', 'cURL: ' . $err . ' ' . $url, 0);
            return null;
        }
        if ($code === 429) {
            $this->retryAfter = max($this->retryAfter, $retry > 0 ? $retry : 60);
            $this->SendDebug('ApiGet', 'HTTP 429, Retry-After ' . $retry . ' ' . $url, 0);
            return null;
        }
        if ($code !== 200) {
            $this->SendDebug('ApiGet', 'HTTP ' . $code . ' ' . $url . ' ' . substr((string) $body, 0, 300), 0);
            return null;
        }
        $json = json_decode((string) $body, true);
        if (!is_array($json)) {
            $this->SendDebug('ApiGet', 'Ungueltiges JSON ' . $url, 0);
            return null;
        }
        $this->SendDebug('ApiGet ' . $path, 'series=' . json_encode(array_column($json['series'] ?? [], 'id')) . ' unit=' . ($json['unit'] ?? '?') . ' until=' . ($json['available_until'] ?? '?'), 0);
        return $json;
    }

    private function latestRow(array $json, bool $complete): ?array
    {
        $rows = $json['data'] ?? [];
        if (!is_array($rows)) {
            return null;
        }
        $now = time();
        $cands = [];
        foreach ($rows as $row) {
            $ts = strtotime((string) ($row['timestamp'] ?? ''));
            if ($ts === false || $ts > $now) {
                continue;
            }
            $vals = array_filter($row['values'] ?? [], fn($v) => is_numeric($v));
            if (!$vals) {
                continue;
            }
            $zeros = count(array_filter($vals, fn($v) => (float) $v === 0.0));
            $cands[] = ['ts' => $ts, 'values' => $vals, 'zeros' => $zeros];
        }
        if (!$cands) {
            return null;
        }
        if ($complete) {
            $min = min(array_column($cands, 'zeros'));
            $f = array_values(array_filter($cands, fn($c) => $c['zeros'] <= $min + 1));
            if ($f) {
                $cands = $f;
            }
        }
        return $cands[count($cands) - 1];
    }

    private function unitFactor(string $unit): float
    {
        return strtoupper($unit) === 'MW' ? 0.001 : 1.0;
    }

    private function parseCurve(array $json): array
    {
        $rows = $json['data'] ?? [];
        $interval = (int) ($json['interval_minutes'] ?? 0) * 60;
        $mul = str_contains(strtolower((string) ($json['unit'] ?? 'eur/mwh')), 'eur/kwh') ? 1000.0 : 1.0;
        $out = [];
        $n = count($rows);
        for ($i = 0; $i < $n; $i++) {
            $s = strtotime((string) ($rows[$i]['timestamp'] ?? ''));
            $p = $this->pickPrice($rows[$i]['values'] ?? []);
            if ($s === false || $p === null) {
                continue;
            }
            $e = isset($rows[$i + 1]['timestamp']) ? strtotime((string) $rows[$i + 1]['timestamp']) : false;
            if ($e === false) {
                $e = $s + ($interval > 0 ? $interval : 3600);
            }
            $out[] = ['s' => $s, 'e' => $e, 'p' => round($p * $mul, 2)];
        }
        return $out;
    }

    private function pickPrice(array $values): ?float
    {
        foreach (['price', 'day_ahead_price', 'day_ahead'] as $k) {
            if (isset($values[$k]) && is_numeric($values[$k])) {
                return (float) $values[$k];
            }
        }
        foreach ($values as $v) {
            if (is_numeric($v)) {
                return (float) $v;
            }
        }
        return null;
    }

    private function findEntry(array $curve, int $now): ?array
    {
        foreach ($curve as $c) {
            if ($c['s'] <= $now && $now < $c['e']) {
                return $c;
            }
        }
        return null;
    }

    private function decodeCurve(string $json): array
    {
        $a = json_decode($json, true);
        return is_array($a) ? $a : [];
    }

    private function curveVar(string $ident): string
    {
        $id = @$this->GetIDForIdent($ident);
        return $id ? (string) GetValue($id) : '[]';
    }

    private function ScheduleNext(): void
    {
        $now = time();
        $next = (intdiv($now, 900) + 1) * 900 + 20;
        $ms = ($next - $now) * 1000;
        if ($this->retryAfter > 0) {
            $ms = ($this->retryAfter + 1) * 1000;
        }
        $this->SetTimerInterval('UpdateTimer', $ms);
    }

    private function CreateProfiles(): void
    {
        $this->floatProfile('ECH.GW', 2, 0, 100, ' GW');
        $this->floatProfile('ECH.Percent', 1, 0, 100, ' %');
        $this->floatProfile('ECH.EURMWh', 2, -500, 1000, ' EUR/MWh');
        $this->floatProfile('ECH.CtKWh', 2, -50, 100, ' ct/kWh');
        if (!IPS_VariableProfileExists('ECH.Signal')) {
            IPS_CreateVariableProfile('ECH.Signal', 1);
            IPS_SetVariableProfileAssociation('ECH.Signal', -1, 'Rot (Netzengpass)', '', 0xAA0000);
            IPS_SetVariableProfileAssociation('ECH.Signal', 0, 'Rot (wenig Erneuerbare)', '', 0xFF0000);
            IPS_SetVariableProfileAssociation('ECH.Signal', 1, 'Gelb', '', 0xFFFF00);
            IPS_SetVariableProfileAssociation('ECH.Signal', 2, 'Gruen (viel Erneuerbare)', '', 0x00FF00);
        }
    }

    private function floatProfile(string $name, int $digits, float $min, float $max, string $suffix): void
    {
        if (!IPS_VariableProfileExists($name)) {
            IPS_CreateVariableProfile($name, 2);
            IPS_SetVariableProfileDigits($name, $digits);
            IPS_SetVariableProfileValues($name, $min, $max, 0);
            IPS_SetVariableProfileText($name, '', $suffix);
        }
    }
}
