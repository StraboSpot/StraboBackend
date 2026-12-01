<?php
// Probe: listMySamples with include_field_origins for one account (read only).
chdir(__DIR__ . '/../../samplesdb');
include_once "../includes/config.inc.php";
include_once "../db.php";
include_once "../neodb.php";
include_once "../samplesdb/services/StraboSamplesService.php";
$svc = new StraboSamplesService($db, $neodb);
$svc->setUserpkey((int)$argv[1]);
$t = microtime(true);
$plain = $svc->listMySamples(array('include_subsystem_flags' => true));
$t1 = microtime(true);
$with = $svc->listMySamples(array('include_subsystem_flags' => true, 'include_field_origins' => true));
$t2 = microtime(true);
$n = 0; $multi = 0; $fieldNo = 0; $ex = array();
foreach ($with as $s) {
    if ($s['field_origins']) { $n++; if (count($ex) < 3) $ex[] = array($s['name'], $s['field_origins']); }
    if (count($s['field_origins']) > 1) $multi++;
    if ($s['has_field_data'] && !$s['field_origins']) $fieldNo++;
}
echo json_encode(array('samples' => count($with), 'same_count' => count($plain) === count($with),
    'plain_has_key' => isset($plain[0]['field_origins']), 'with_origins' => $n, 'several' => $multi,
    'field_data_but_no_origin' => $fieldNo, 'ms_plain' => round(($t1 - $t) * 1000), 'ms_with' => round(($t2 - $t1) * 1000),
    'examples' => $ex), JSON_PRETTY_PRINT) . "\n";
