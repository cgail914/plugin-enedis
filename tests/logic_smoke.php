<?php
// Self-contained behavioral checks. Does not modify Jeedom.
date_default_timezone_set('Europe/Zurich');
function __($text, $file = null) { return $text; }
class eqLogic { public function getHumanName() { return '[SmokeTest][Enedis]'; } }
class cmd {}
class log { public static function add($class, $level, $message) {} }
class history {
  public static function removes($id, $start, $end) {
    $cmd = FakeCmd::$registry[$id];
    foreach ($cmd->values as $date => $value) {
      if ($date >= $start && $date <= $end) unset($cmd->values[$date]);
    }
  }
}
class FakeHistory {
  public function __construct(private $date, private $value) {}
  public function getDatetime() { return $this->date; }
  public function getValue() { return $this->value; }
}
class FakeCmd extends cmd {
  public static $registry = [];
  public $values = [];
  public function __construct(private $id, private $logical) { self::$registry[$id] = $this; }
  public function getId() { return $this->id; }
  public function getLogicalId() { return $this->logical; }
  public function getHumanName() { return $this->logical; }
  public function formatValue($value) { return $value; }
  public function getHistory($start, $end) {
    $out = [];
    foreach ($this->values as $date => $value) {
      if ($date >= $start && $date <= $end) $out[] = new FakeHistory($date, $value);
    }
    return $out;
  }
  public function addHistoryValue($value, $date) { $this->values[$date] = $value; }
  public function event($value, $date) { $this->addHistoryValue($value, $date); }
}
function check($expected, $actual, $label) {
  if ($expected !== $actual) {
    throw new RuntimeException($label . ': expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
  }
  echo "OK: $label\n";
}
$source = realpath(__DIR__ . '/../core/class/enedis.class.php');
if (!$source) throw new RuntimeException('Run this test from the cloned repository.');
$root = sys_get_temp_dir() . '/enedis-smoke-' . getmypid();
$target = $root . '/html/plugins/enedis/core/class/enedis.class.php';
$core = $root . '/html/core/php/core.inc.php';
@mkdir(dirname($target), 0777, true);
@mkdir(dirname($core), 0777, true);
copy($source, $target);
file_put_contents($core, '<?php');
require $target;
$plugin = new enedis();
$curve = new FakeCmd(1, 'consumption_load_curve');
$plugin->recordData($curve, 120, '2026-12-08 00:30:00');
$plugin->recordData($curve, 125, '2026-12-08 01:00:00');
check(2, count($curve->values), 'Two half-hours on one day saved');
$plugin->recordData($curve, 120, '2026-12-08 00:30:00');
check(2, count($curve->values), 'Identical sample not duplicated');
$plugin->recordData($curve, 130, '2026-12-08 00:30:00');
check(130, $curve->values['2026-12-08 00:30:00'], 'One sample corrected');
check(125, $curve->values['2026-12-08 01:00:00'], 'Neighboring sample untouched');
$daily = new FakeCmd(2, 'daily_consumption');
$first = date('Y-m-d', strtotime('-3 days', strtotime('yesterday')));
for ($i = 0; $i < 4; $i++) {
  $day = date('Y-m-d', strtotime('+' . $i . ' days', strtotime($first)));
  $daily->values[$day . ' 00:00:00'] = 10;
}
$method = new ReflectionMethod(enedis::class, 'dailyBackfillStart');
check(null, $method->invoke($plugin, $daily, 4), 'Complete daily history');
$missing = date('Y-m-d', strtotime('+2 days', strtotime($first)));
unset($daily->values[$missing . ' 00:00:00']);
check($first, $method->invoke($plugin, $daily, 4), 'Missing internal day');
$recentCurve = new FakeCmd(3, 'consumption_load_curve');
$dayStart = strtotime('yesterday');
$nextDay = strtotime('today');
for ($slot = $dayStart + 1800; $slot <= $nextDay; $slot += 1800) {
  $recentCurve->values[date('Y-m-d H:i:s', $slot)] = 12;
}
$method = new ReflectionMethod(enedis::class, 'loadBackfillStart');
check(null, $method->invoke($plugin, $recentCurve, 1), 'Complete half-hour day');
unset($recentCurve->values[date('Y-m-d H:i:s', $dayStart + 3600)]);
check(date('Y-m-d', $dayStart), $method->invoke($plugin, $recentCurve, 1), 'Missing internal half-hour');
$monthly = new FakeCmd(4, 'monthly_consumption');
$yearly = new FakeCmd(5, 'yearly_consumption');
foreach ([1 => 10, 2 => 20, 3 => 30] as $d => $value) {
  $day = date('Y') . '-01-' . sprintf('%02d', $d);
  $daily->values[$day . ' 00:00:00'] = $value;
  $monthly->values[$day . ' 00:00:00'] = 0;
  $yearly->values[$day . ' 00:00:00'] = 0;
}
$method = new ReflectionMethod(enedis::class, 'rebuildDailyTotals');
$method->invoke($plugin, $daily, $monthly, $yearly, date('Y') . '-01-02');
check(30.0, (float)$monthly->values[date('Y') . '-01-02 00:00:00'], 'Monthly cumulative recomputed');
check(60.0, (float)$yearly->values[date('Y') . '-01-03 00:00:00'], 'Yearly cumulative recomputed');
@unlink($target);
@unlink($core);
echo "All standalone checks passed; Jeedom integration still untested.\n";
