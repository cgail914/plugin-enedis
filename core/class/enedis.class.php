<?php

/* This file is part of Jeedom.
*
* Jeedom is free software: you can redistribute it and/or modify
* it under the terms of the GNU General Public License as published by
* the Free Software Foundation, either version 3 of the License, or
* (at your option) any later version.
*
* Jeedom is distributed in the hope that it will be useful,
* but WITHOUT ANY WARRANTY; without even the implied warranty of
* MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
* GNU General Public License for more details.
*
* You should have received a copy of the GNU General Public License
* along with Jeedom. If not, see <http://www.gnu.org/licenses/>.
*/

/* * ***************************Includes********************************* */
require_once __DIR__  . '/../../../../core/php/core.inc.php';

class enedis extends eqLogic {
  private $quotaBlocked = false;
  private $quotaRetryAt = null;

  public static $_widgetPossibility = array(
    'custom' => true,
    'parameters' => array(
      'BGEnedis' => array(
        'name' => 'Template : background-color',
        'type' => 'color',
        'default' => '#a3cc28',
        'allow_transparent' => true,
        'allow_displayType' => true
      ),
      'BGTitle' => array(
        'name' => 'Template : titlebar-color',
        'type' => 'color',
        'default' => '',
        'allow_transparent' => true,
        'allow_displayType' => true
      )
    )
  );

  public static function cleanCrons($eqLogicId) {
    $crons = cron::searchClassAndFunction(__CLASS__, 'pull', '"enedis_id":' . $eqLogicId);
    if (!empty($crons)) {
      foreach ($crons as $cron) {
        $cron->remove(false);
      }
    }
  }

  public static function pull($options) {
    $eqLogic = self::byId($options['enedis_id']);
    if (!is_object($eqLogic)) {
      self::cleanCrons($options['enedis_id']);
      throw new Exception(__('Tâche supprimée car équipement non trouvé', __FILE__) . ' (ID) : ' . $options['enedis_id']);
    }
    unset($options['enedis_id']);
    sleep(mt_rand(1, 59));
    $eqLogic->refreshData(null, $options);
  }

  public function reschedule($options = array(), $_retryAt = null) {
    // Fixed daily slots: 08:00, 10:00, 12:00, 14:00, 16:00.
    // Schedule the earliest slot after the retry deadline, never earlier
    // than the cloud/Enedis backoff requirement.
    $notBefore = empty($options) && $_retryAt === null
      ? strtotime('tomorrow 08:00')
      : time() + 60;
    if ($_retryAt !== null) {
      $notBefore = max(time() + 60, (int) $_retryAt);
    }
    $next_launch = null;
    for ($dayOffset = 0; $dayOffset <= 3 && $next_launch === null; $dayOffset++) {
      $day = date('Y-m-d', strtotime('+' . $dayOffset . ' days'));
      foreach (array(8, 10, 12, 14, 16) as $hour) {
        $slot = strtotime($day . ' ' . sprintf('%02d:00', $hour));
        if ($slot >= $notBefore && $slot > time()) {
          $next_launch = $slot;
          break;
        }
      }
    }
    if ($next_launch === null) {
      $next_launch = strtotime('tomorrow 08:00');
    }
    log::add(__CLASS__, 'debug', $this->getHumanName() . ' ' . __('Prochaine programmation', __FILE__) . ' : ' . date('d/m/Y H:i', $next_launch));
    $options['enedis_id'] = intval($this->getId());
    self::cleanCrons($options['enedis_id']);
    $cron = (new cron)
      ->setClass(__CLASS__)
      ->setFunction('pull')
      ->setOption($options)
      ->setTimeout(25)
      ->setOnce(1);
    $cron->setSchedule(cron::convertDateToCron($next_launch));
    $cron->save();
  }

  /**
   * Find the oldest absent day within the rolling recovery horizon.
   * API requests are bounded to 90 days and include a two-day overlap.
   * Existing historical entries are never removed for absent API points.
   */
  private function dailyBackfillStart($cmd, $days = 90) {
    $lastDay = date('Y-m-d', strtotime('yesterday'));
    $firstDay = date('Y-m-d', strtotime('-' . ($days - 1) . ' days', strtotime($lastDay)));
    $known = array();
    foreach ($cmd->getHistory($firstDay . ' 00:00:00', $lastDay . ' 23:59:59') as $item) {
      $known[substr($item->getDatetime(), 0, 10)] = true;
    }
    $firstMissing = null;
    for ($t = strtotime($firstDay); $t <= strtotime($lastDay); $t = strtotime('+1 day', $t)) {
      $day = date('Y-m-d', $t);
      if (!isset($known[$day])) {
        $firstMissing = $day;
        break;
      }
    }
    if ($firstMissing === null) {
      return null;
    }
    $overlap = date('Y-m-d', strtotime('-2 days', strtotime($firstMissing)));
    return max($firstDay, $overlap);
  }

  /**
   * Find the earliest missing half-hour in the rolling 90-day history.
   * A measure at 00:00 belongs to the previous delivery day.
   * Daylight-saving changes are handled using actual elapsed half-hours.
   */
  private function loadBackfillStart($cmd, $days = 90) {
    $yesterday = strtotime('yesterday');
    $firstDay = strtotime('-' . ($days - 1) . ' days', $yesterday);
    $firstDate = date('Y-m-d', $firstDay);
    $known = array();
    foreach ($cmd->getHistory($firstDate . ' 00:00:00', date('Y-m-d') . ' 00:00:00') as $item) {
      $known[$item->getDatetime()] = true;
    }
    for ($day = $firstDay; $day <= $yesterday; $day = strtotime('+1 day', $day)) {
      $next = strtotime('+1 day', $day);
      for ($slot = $day + 1800; $slot <= $next; $slot += 1800) {
        if (!isset($known[date('Y-m-d H:i:s', $slot)])) {
          return max($firstDate, date('Y-m-d', strtotime('-1 day', $day)));
        }
      }
    }
    return null;
  }

  /**
   * Recompute cumulative monthly/yearly values from actual daily history.
   * The first changed date is used to avoid rewriting unaffected earlier days.
   */
  private function rebuildDailyTotals($dailyCmd, $monthlyCmd, $yearlyCmd, $firstChanged) {
    $yearStart = substr($firstChanged, 0, 4) . '-01-01';
    $history = $dailyCmd->getHistory($yearStart . ' 00:00:00', date('Y-m-d') . ' 23:59:59');
    $dailyValues = array();
    foreach ($history as $item) {
      $day = substr($item->getDatetime(), 0, 10);
      $dailyValues[$day] = (float) $item->getValue();
    }
    ksort($dailyValues, SORT_STRING);
    $month = $year = '';
    $monthTotal = $yearTotal = 0;
    $count = 0;
    foreach ($dailyValues as $day => $value) {
      if (substr($day, 0, 4) !== $year) {
        $year = substr($day, 0, 4);
        $yearTotal = 0;
      }
      if (substr($day, 0, 7) !== $month) {
        $month = substr($day, 0, 7);
        $monthTotal = 0;
      }
      $monthTotal += $value;
      $yearTotal += $value;
      if ($day >= $firstChanged) {
        $function = ($day === date('Y-m-d', strtotime('yesterday'))) ? 'event' : 'addHistoryValue';
        $timestamp = $day . ' 00:00:00';
        $this->recordData($monthlyCmd, $monthTotal, $timestamp, $function);
        $this->recordData($yearlyCmd, $yearTotal, $timestamp, $function);
        $count++;
      }
    }
    log::add(__CLASS__, 'info', $this->getHumanName() .
      ' Cumulative totals rebuilt from ' . $firstChanged . ' (' . $count . ' days)');
  }

  public function refreshData($_startDate = null, $_toRefresh = array()) {
    if ($this->getIsEnable() == 1) {
      log::add(__CLASS__, 'debug', $this->getHumanName() . ' -----------------------------------------------------------------------');
      log::add(__CLASS__, 'debug', $this->getHumanName() . ' *** ' . __("Début d'interrogation des serveurs Enedis", __FILE__) . ' ***');
      if (empty($_startDate)) {
        $start_date = date('Y-01-01', strtotime('-1 day'));
        // The load-curve request window is chosen per meter below.
        // Use five-day chunks to allow gradual recovery of delayed data.
        $start_date_load = date('Y-m-d', strtotime('-5 days'));
        $end_date = $end_date_load = date('Y-m-d');
      } else {
        $start_date = $start_date_load = $_startDate;
        $end_date = date('Y-01-01');
        $end_date_load = date('Y-m-d', strtotime('+7 days ' . $_startDate));
      }

      $measureTypes = ($this->getConfiguration('measure_type') != 'both') ? [$this->getConfiguration('measure_type')] : ['consumption', 'production'];
      foreach ($measureTypes as $measureType) {
        $measureName = ($measureType == 'consumption') ? 'consommation' : 'production';
        $dailyCmd = $this->getCmd('info', 'daily_' . $measureType);
        $dailyCmd->execCmd();
        $dailyStart = empty($_startDate) ? $this->dailyBackfillStart($dailyCmd) : $start_date;
        if (empty($_startDate) && $dailyStart === null) {
          log::add(__CLASS__, 'debug', $this->getHumanName() . ' Daily ' . $measureType . ' history complete over last 90 days');
        } else if (empty($_toRefresh) || isset($_toRefresh['daily_' . $measureType])) {
          $to_refresh['daily_' . $measureType] = true;
          $monthlyCmd = $this->getCmd('info', 'monthly_' . $measureType);
          $yearlyCmd = $this->getCmd('info', 'yearly_' . $measureType);
          $currentMonth = $currentYear = '';
          $firstChanged = null;

          log::add(__CLASS__, 'debug', $this->getHumanName() . ' ' . __('Récupération des données journalières', __FILE__) . ' : ' . $measureType . '?start=' . $dailyStart . '&end=' . $end_date);
          foreach ($this->getMeasures($measureName . '_quotidienne', $dailyStart, $end_date) as $date => $value) {
            $valueTimestamp = strtotime($date);
            $day = date('Y-m-d', $valueTimestamp);

            if (empty($_startDate)) {
              if ($this->recordData($dailyCmd, $value, $day . ' 00:00:00',
                $day === date('Y-m-d', strtotime('yesterday')) ? 'event' : 'addHistoryValue')) {
                if ($firstChanged === null || $day < $firstChanged) {
                  $firstChanged = $day;
                }
              }
            } else {
              // Preserve the existing manual-history behavior.
              if (date('Y-m', $valueTimestamp) != $currentMonth) {
                $currentMonth = date('Y-m', $valueTimestamp);
                $returnMonthValue = 0;
              }
              if (date('Y', $valueTimestamp) != $currentYear) {
                $currentYear = date('Y', $valueTimestamp);
                $returnYearValue = 0;
              }
              $returnMonthValue += $value;
              $returnYearValue += $value;
              $this->recordData($dailyCmd, $value, $day . ' 00:00:00');
              $this->recordData($monthlyCmd, $returnMonthValue, $day . ' 00:00:00');
              $this->recordData($yearlyCmd, $returnYearValue, $day . ' 00:00:00');
            }
          }
          if (empty($_startDate)) {
            if ($firstChanged !== null) {
              $this->rebuildDailyTotals($dailyCmd, $monthlyCmd, $yearlyCmd, $firstChanged);
            }
            // The presence of every day matters, not only the latest date.
            if ($this->dailyBackfillStart($dailyCmd) === null) {
              unset($to_refresh['daily_' . $measureType]);
            }
          }
        }

        if ($this->getConfiguration('no_load_curve', 0) != 1) {
          $loadCmd = $this->getCmd('info', $measureType . '_load_curve');
          $loadCmd->execCmd();
          $loadKey = $measureType . '_load_curve';
          $missingBefore = empty($_startDate) ? $this->loadBackfillStart($loadCmd) : null;
          if (empty($_startDate) && $missingBefore === null) {
            log::add(__CLASS__, 'debug', $this->getHumanName() .
              ' Load curve complete over last 90 days: ' . $measureType);
          } else if (empty($_toRefresh) || isset($_toRefresh[$loadKey])) {
            $to_refresh[$loadKey] = true;
            $resource = 'courbe_de_charge_' . $measureName;

            if (!empty($_startDate)) {
              // Keep the manual historical retrieval unchanged: one 7-day request.
              log::add(__CLASS__, 'debug', $this->getHumanName() . ' ' .
                __('Récupération des données horaires', __FILE__) . ' : ' .
                $measureType . '?start=' . $start_date_load . '&end=' . $end_date_load);
              foreach ($this->getMeasures($resource, $start_date_load, $end_date_load) as $date => $value) {
                $this->recordData($loadCmd, $value, $date);
              }
            } else {
              // Priority 1: recent five-day period, irrespective of older gaps.
              $recentStart = date('Y-m-d', strtotime('-5 days'));
              $recentEnd = date('Y-m-d');
              log::add(__CLASS__, 'debug', $this->getHumanName() .
                ' Load curve RECENT ' . $measureType . ': ' . $recentStart . ' -> ' . $recentEnd);
              $recentMeasures = $this->getMeasures($resource, $recentStart, $recentEnd);
              foreach ($recentMeasures as $date => $value) {
                $this->recordData($loadCmd, $value, $date,
                  $date >= date('Y-m-d') ? 'event' : 'addHistoryValue');
              }

              // Priority 2: fill the oldest gap, if it is outside the recent
              // request. At most one additional request per cycle and stream.
              // Never continue after a quota error.
              if (!$this->quotaBlocked) {
                $backfillStart = $this->loadBackfillStart($loadCmd);
                if ($backfillStart !== null) {
                  $backfillEnd = min(date('Y-m-d'), date('Y-m-d', strtotime('+5 days ' . $backfillStart)));
                  // Avoid a redundant API call while the backfill window overlaps
                  // the recent request. The rolling 90-day scan will retry the
                  // old gap when its five-day window is outside the recent period.
                  if ($backfillEnd <= $recentStart) {
                    log::add(__CLASS__, 'debug', $this->getHumanName() .
                      ' Load curve BACKFILL ' . $measureType . ': ' .
                      $backfillStart . ' -> ' . $backfillEnd);
                    foreach ($this->getMeasures($resource, $backfillStart, $backfillEnd) as $date => $value) {
                      $this->recordData($loadCmd, $value, $date);
                    }
                  } else {
                    log::add(__CLASS__, 'debug', $this->getHumanName() .
                      ' Load curve BACKFILL skipped (overlaps RECENT): ' . $measureType .
                      ' ' . $backfillStart . ' -> ' . $backfillEnd);
                  }
                }
              }

              if ($this->loadBackfillStart($loadCmd) === null) {
                unset($to_refresh[$loadKey]);
              }
            }
          }
        }

        if ($measureType == 'consumption') {
          $dailyMaxCmd = $this->getCmd('info', 'daily_' . $measureType . '_max_power');
          $dailyMaxCmd->execCmd();
          $powerStart = empty($_startDate) ? $this->dailyBackfillStart($dailyMaxCmd) : $start_date;
          if (empty($_startDate) && $powerStart === null) {
            log::add(__CLASS__, 'debug', $this->getHumanName() .
              ' Maximum power history complete over last 90 days');
          } else if (empty($_toRefresh) || isset($_toRefresh['daily_' . $measureType . '_max_power'])) {
            $to_refresh['daily_' . $measureType . '_max_power'] = true;

            log::add(__CLASS__, 'debug', $this->getHumanName() . ' ' .
              __('Récupération des données de puissance', __FILE__) . ' : ' .
              $measureType . '?start=' . $powerStart . '&end=' . $end_date);
            foreach ($this->getMeasures('puissance_conso_max_quotidienne', $powerStart, $end_date, '&mesuresPas=P1D&grandeurPhysique=PMA') as $date => $value) {
              $day = substr($date, 0, 10);
              if (empty($_startDate) && $day === date('Y-m-d', strtotime('yesterday'))) {
                $this->recordData($dailyMaxCmd, $value, $date, 'event');
              } else {
                $this->recordData($dailyMaxCmd, $value, $date);
              }
            }
            if (empty($_startDate) && $this->dailyBackfillStart($dailyMaxCmd) === null) {
              unset($to_refresh['daily_' . $measureType . '_max_power']);
            }
          }
        }
      }

      if (empty($_startDate)) {
        $this->refreshWidget();
        if ($this->quotaBlocked) {
          $this->reschedule(array(), $this->quotaRetryAt);
        } else if (empty($to_refresh)) {
          log::add(__CLASS__, 'debug', $this->getHumanName() . ' ' . __('Toutes les données ont été récupérées', __FILE__));
          $this->reschedule();
        } else if (date('G') >= 16) {
          log::add(__CLASS__, 'debug', $this->getHumanName() . ' ' . __('Arrêt des appels aux serveurs Enedis', __FILE__));
          $this->reschedule();
        } else {
          log::add(__CLASS__, 'info', $this->getHumanName() . ' ' . __("Certaines données n'ont pas été récupérées", __FILE__) . ' : ' . implode(' ', array_keys($to_refresh)));
          $this->reschedule($to_refresh);
        }
      }
      log::add(__CLASS__, 'debug', $this->getHumanName() . ' *** ' . __("Fin d'interrogation des serveurs Enedis", __FILE__) . ' ***');
    }
  }

  public function callEnedis($_path) {
    try {
      $url = config::byKey('service::cloud::url') . '/service/enedis2?path=' . urlencode($_path);
      $request_http = new com_http($url);
      $request_http->setHeader(array('Content-Type: application/json', 'Autorization: ' . sha512(mb_strtolower(config::byKey('market::username')) . ':' . config::byKey('market::password'))));
      $result = json_decode($request_http->exec(30, 1), true);
    } catch (exception $e) {
      $result = array('error' => $e);
    }
    return $result;
  }

  public function getMeasures(string $_resource, string $_start, string $_end, string $_params = ''): array {
    if ($this->quotaBlocked) {
      return array();
    }
    $data = $this->callEnedis('/mesure_synchrone_auto/v2/' . $_resource . '?pointId=' . $this->getConfiguration('usage_point_id') . '&dateDebut=' . $_start . '&dateFin=' . $_end . $_params);
    // Temporary diagnostics: response envelope only, never log the PDL, tokens,
    // cloud URL, raw payload or individual consumption values.
    // This distinguishes a partial API response from a local history issue.
    $diag = array(
      'resource' => $_resource,
      'requested' => $_start . ' -> ' . $_end,
      'response_type' => gettype($data)
    );
    if (is_array($data)) {
      $diag['top_level_keys'] = array_slice(array_keys($data), 0, 20);
      $diag['grandeur_count'] = isset($data['grandeur']) && is_array($data['grandeur'])
        ? count($data['grandeur']) : 0;
      if (isset($data['grandeur'][0]['points']) && is_array($data['grandeur'][0]['points'])) {
        $pointDates = array();
        foreach ($data['grandeur'][0]['points'] as $point) {
          if (isset($point['d']) && is_string($point['d'])) {
            $pointDates[] = $point['d'];
          }
        }
        $diag['points'] = count($data['grandeur'][0]['points']);
        $diag['dated_points'] = count($pointDates);
        if (count($pointDates) > 0) {
          $diag['first'] = min($pointDates);
          $diag['last'] = max($pointDates);
        }
      } else {
        $diag['points'] = 'missing';
      }
      if (isset($data['code']) && is_scalar($data['code'])) {
        $diag['code'] = substr((string) $data['code'], 0, 40);
      }
      if (isset($data['error']) && is_scalar($data['error'])) {
        // Error messages can contain identifiers: report only recognized categories.
        $errorKind = (string) $data['error'];
        $diag['error_kind'] = stripos($errorKind, 'Quotas exceeded') !== false
          ? 'quota'
          : (strcasecmp(trim($errorKind), 'Not Found') === 0 ? 'Not Found' : 'other');
      }
      if (isset($data['error_description']) && is_scalar($data['error_description'])) {
        $desc = (string) $data['error_description'];
        $diag['error_description_kind'] = stripos($desc, 'sous-ressource demand') !== false
          ? 'subresource unavailable' : 'other';
      }
    }
    log::add(__CLASS__, 'info', $this->getHumanName() . ' API DIAG ' .
      json_encode($diag, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

    $errorText = isset($data['error']) && is_scalar($data['error']) ? (string) $data['error'] : '';
    $quotaError = is_array($data) && (
      (isset($data['code']) && (string) $data['code'] === '900804') ||
      stripos($errorText, 'Quotas exceeded for enedis2') !== false
    );
    if ($quotaError) {
      log::add(__CLASS__, 'warning', $this->getHumanName() .
        ' API ' . $_resource . ' : ' . json_encode($data, JSON_UNESCAPED_SLASHES));
      $this->quotaBlocked = true;

      if (isset($data['code']) && (string) $data['code'] === '900804') {
        // Respect the upstream recovery time, plus a two-hour buffer.
        $retryAt = time() + 2 * 3600;
        if (!empty($data['nextAccessTime'])) {
          $apiTime = strtotime($data['nextAccessTime']);
          if ($apiTime !== false) {
            $retryAt = max($retryAt, $apiTime + 2 * 3600);
          }
        }
        $reason = 'Enedis 900804';
      } else {
        $retryAt = time() + 24 * 3600 + 300;
        $reason = 'Jeedom Cloud';
      }
      $this->quotaRetryAt = $retryAt;
      log::add(__CLASS__, 'warning', $this->getHumanName() .
        ' Quota blocked (' . $reason . '), requested retry: ' . date('d/m/Y H:i:s', $retryAt));
      return array();
    }
    if (!isset($data['grandeur'][0]['points'])) {
      if (isset($data['error'])) {
        $description = isset($data['error_description']) && is_scalar($data['error_description'])
          ? (string) $data['error_description'] : '';
        // The Enedis API returns this specific 404 when no load-curve data
        // exists for the requested period. Keep other API errors as warnings.
        $noLoadCurveData = strpos($_resource, 'courbe_de_charge_') === 0
          && strcasecmp(trim($errorText), 'Not Found') === 0
          && stripos($description, 'sous-ressource demand') !== false
          && stripos($description, 'existe pas') !== false;
        if ($noLoadCurveData) {
          log::add(__CLASS__, 'info', $this->getHumanName() .
            ' Aucune donnée disponible pour ' . $_resource . ' : ' . $_start . ' -> ' . $_end);
        } else {
          log::add(__CLASS__, 'warning', $this->getHumanName() . ' ' .
            __('Erreur lors de la récupération des données', __FILE__) .
            ' ' . $_resource . ' : ' . $data['error'] . ($description !== '' ? ' ' . $description : ''));
        }
      } else {
        log::add(__CLASS__, 'warning', $this->getHumanName() . ' ' . __('Réponse inattendue pour', __FILE__) . ' ' . $_resource . ' : ' . json_encode($data));
      }
      return array();
    }
    $measures = array();
    foreach ($data['grandeur'][0]['points'] as $point) {
      $measures[$point['d']] = $point['v'];
    }
    log::add(__CLASS__, 'info', $this->getHumanName() . ' API ' . $_resource .
      ' : ' . count($measures) . ' points' .
      (count($measures) > 0
        ? ', first=' . min(array_keys($measures)) . ', last=' . max(array_keys($measures))
        : ', no points'));
    return $measures;
  }

  public function recordData($cmd, $value, $date, $function = 'addHistoryValue') {
    $formattedValue = $cmd->formatValue($value);
    $isLoad = strpos($cmd->getLogicalId(), 'load') !== false;
    if ($isLoad) {
      // Every half-hour has its own value. Checking whether ANY value exists
      // later on the same day silently discarded almost all load-curve points.
      $day = substr($date, 0, 10);
      $histories = $cmd->getHistory($day . ' 00:00:00', $day . ' 23:59:59');
      $exact = array();
      foreach ($histories as $historyItem) {
        if ($historyItem->getDatetime() === $date) {
          $exact[] = $historyItem;
        }
      }
      $histories = $exact;
    } else {
      $day = substr($date, 0, 10);
      $histories = $cmd->getHistory($day . ' 00:00:00', $day . ' 23:59:59');
    }

    if (empty($histories)) {
      $record = true;
    } elseif (count($histories) > 1 || (float) $histories[0]->getValue() != (float) $formattedValue) {
      log::add(__CLASS__, 'debug', $cmd->getHumanName() . ' ' .
        __("Correction de l'historique", __FILE__) . ' : ' . $date .
        ' => ' . $histories[0]->getValue() . ' > ' . $formattedValue);
      if ($isLoad) {
        history::removes($cmd->getId(), $date, $date);
      } else {
        history::removes($cmd->getId(), $day . ' 00:00:00', $day . ' 23:59:59');
      }
      $record = true;
    } else {
      $record = false;
    }

    if ($record) {
      if ($function === 'event') {
        log::add(__CLASS__, 'debug', $cmd->getHumanName() . ' ' .
          __('Mise à jour de la valeur', __FILE__) . ' : ' . $date . ' => ' . $formattedValue);
        $cmd->event($value, $date);
      } else {
        log::add(__CLASS__, 'debug', $cmd->getHumanName() . ' ' .
          __('Enregistrement historique', __FILE__) . ' : ' . $date . ' => ' . $formattedValue);
        $cmd->addHistoryValue($formattedValue, $date);
      }
    }
    return $record;
  }

  public function preInsert() {
    $this->setDisplay('height', '332px');
    $this->setDisplay('width', '192px');
    $this->setCategory('energy', 1);
    $this->setIsEnable(1);
    $this->setIsVisible(1);
    $this->setDisplay('advanceWidgetParameterBGTitledashboard-default', 0);
    $this->setDisplay('advanceWidgetParameterBGTitlemobile-default', 0);
    $this->setDisplay('advanceWidgetParameterBGTitledashboard-transparent', 1);
    $this->setDisplay('advanceWidgetParameterBGTitlemobile-transparent', 1);
  }

  public function preUpdate() {
    if ($this->getIsEnable() == 1) {
      $usagePointId = $this->getConfiguration('usage_point_id');
      if (empty($usagePointId)) {
        throw new Exception(__("L'identifiant du point de livraison (PDL) doit être renseigné", __FILE__));
      }
      if (strlen($usagePointId) != 14) {
        throw new Exception(__("L'identifiant du point de livraison (PDL) doit contenir 14 caractères", __FILE__));
      }
    }
  }

  public function postUpdate() {
    if ($this->getIsEnable() == 1) {
      if (!is_file(dirname(__FILE__) . '/../config/cmds/commands.json')) {
        throw new Exception(__('Fichier de création de commandes non trouvé', __FILE__));
      }

      $refreshCmd = $this->getCmd(null, 'refresh');
      if (!is_object($refreshCmd)) {
        log::add(__CLASS__, 'debug', $this->getHumanName() . ' ' . __('Création commande : refresh/Rafraîchir', __FILE__));
        $refreshCmd = (new enedisCmd)
          ->setLogicalId('refresh')
          ->setEqLogic_id($this->getId())
          ->setName(__('Rafraîchir', __FILE__))
          ->setType('action')
          ->setSubType('other')
          ->setOrder(0)
          ->save();
      }

      $cmdsArray = json_decode(file_get_contents(dirname(__FILE__) . '/../config/cmds/commands.json'), true);
      $measureTypes = ($this->getConfiguration('measure_type') != 'both') ? [$this->getConfiguration('measure_type')] : ['consumption', 'production'];
      foreach ($measureTypes as $measureType) {
        $this->createCommands($cmdsArray[$measureType]);
      }
      $this->refreshData();
    } else {
      self::cleanCrons(intval($this->getId()));
    }
  }

  public function preRemove() {
    self::cleanCrons(intval($this->getId()));
  }

  public function createCommands($type) {
    foreach ($type as $cmd2create) {
      if ($this->getConfiguration('no_load_curve', 0) == 1 && in_array($cmd2create['logicalId'], ['consumption_load_curve', 'production_load_curve'])) {
        continue;
      }
      $cmd = $this->getCmd(null, $cmd2create['logicalId']);
      if (!is_object($cmd)) {
        log::add(__CLASS__, 'debug', $this->getHumanName() . ' ' . __('Création commande', __FILE__) . ' : ' . $cmd2create['logicalId'] . '/' . $cmd2create['name']);
        $cmd = (new enedisCmd)
          ->setLogicalId($cmd2create['logicalId'])
          ->setEqLogic_id($this->getId())
          ->setName($cmd2create['name'])
          ->setType('info')
          ->setSubType('numeric')
          ->setTemplate('dashboard', 'tile')
          ->setTemplate('mobile', 'tile')
          ->setDisplay('showStatsOndashboard', 0)
          ->setDisplay('showStatsOnmobile', 0)
          ->setDisplay('graphType', $cmd2create['graphType'])
          ->setUnite($cmd2create["unite"])
          ->setOrder($cmd2create["order"])
          ->setIsVisible($cmd2create['isVisible'])
          ->setIsHistorized($cmd2create['isHistorized']);
        if (isset($cmd2create['generic_type'])) {
          $cmd->setGeneric_type($cmd2create['generic_type']);
        }
        if (isset($cmd2create['configuration'])) {
          foreach ($cmd2create['configuration'] as $key => $value) {
            $cmd->setConfiguration($key, $value);
          }
        }
        $cmd->save();
      }
    }
  }

  public function toHtml($_version = 'dashboard') {
    $replace = $this->preToHtml($_version);
    if (!is_array($replace)) {
      return $replace;
    }
    $version = jeedom::versionAlias($_version);

    foreach (($this->getCmd('info')) as $cmd) {
      $logical = $cmd->getLogicalId();
      $collectDate = $cmd->getCollectDate();
      $expectedCollectDate = (in_array($logical, ['consumption_load_curve', 'production_load_curve'])) ? date('Y-m-d') : date('Y-m-d', strtotime('-1 day'));

      $replace['#' . $logical . '_id#'] = $cmd->getId();
      $replace['#' . $logical . '#'] = $cmd->execCmd();
      $replace['#' . $logical . '_unite#'] = $cmd->getUnite();
      $replace['#' . $logical . '_collect#'] = $collectDate;
      $replace['#' . $logical . '_toDate#'] = ($collectDate >= $expectedCollectDate) ? 1 : 0;
    }
    $replace['#measureType#'] = $this->getConfiguration('measure_type');
    $replace['#noLoadCurve#'] = $this->getConfiguration('no_load_curve', 0);

    return $this->postToHtml($_version, template_replace($replace, getTemplate('core', $version, 'enedis.template', __CLASS__)));
  }
}

class enedisCmd extends cmd {
  public function execute($_options = array()) {
    if ($this->getLogicalId() == 'refresh') {
      return $this->getEqLogic()->refreshData();
    }
  }
}
