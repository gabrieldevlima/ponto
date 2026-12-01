<?php
/**
 * Motor de cálculo de TOTAIS por colaborador para um período.
 *
 * Fonte única da verdade usada pela geração de relatórios EM LOTE (resumo
 * consolidado, 1 linha por colaborador) — reports.php e reports_financial.php.
 *
 * A lógica aqui é uma extração COMPORTAMENTO-PRESERVADORA do cálculo que já
 * existia inline nessas duas páginas. As duas têm regras de `expected`
 * DIFERENTES e isso é intencional (ver comentários) — não "corrigir".
 *
 * Trabalha em minutos/floats; a formatação (minutes_to_hhmm, number_format)
 * fica a cargo de quem renderiza.
 */

if (!function_exists('report_hours_label')) {
    /**
     * Formata minutos como DURAÇÃO legível (não como hora de relógio).
     *   0     -> "0h"
     *   493   -> "8h 13min"
     *   3960  -> "66h"
     *   9706  -> "161h 46min"
     */
    function report_hours_label(int $minutes): string {
        if ($minutes <= 0) return '0h';
        $h = intdiv($minutes, 60);
        $m = $minutes % 60;
        return $m === 0 ? ($h . 'h') : ($h . 'h ' . sprintf('%02d', $m) . 'min');
    }
}

if (!function_exists('_report_load_schedule_map')) {
    /**
     * Carrega a grade horária do colaborador indexada por dia da semana (0=Dom..6=Sáb).
     *
     * @return array modo 'classes' => [w => ['cc'=>int,'cm'=>int]];
     *               modo 'time'    => [w => ['start'=>?string,'end'=>?string,'end_next_day'=>int,'break'=>int]]
     */
    function _report_load_schedule_map(PDO $pdo, int $teacherId, string $mode): array {
        // Detecta 1x se a coluna end_next_day existe (migration pode não ter sido
        // aplicada em todos os bancos). Sem ela, compute_schedule_window usa o
        // fallback heurístico (end <= start ⇒ cruza meia-noite).
        static $hasEndNextDay = null;
        $map = [];
        if ($mode === 'time') {
            if ($hasEndNextDay === null) {
                $hasEndNextDay = false;
                try {
                    $chk = $pdo->query("SHOW COLUMNS FROM collaborator_time_schedules LIKE 'end_next_day'");
                    $hasEndNextDay = ($chk && $chk->fetch() !== false);
                } catch (\Throwable $e) { $hasEndNextDay = false; }
            }
            $cols = $hasEndNextDay
                ? "weekday, start_time, end_time, end_next_day, break_minutes"
                : "weekday, start_time, end_time, break_minutes";
            $st = $pdo->prepare("SELECT $cols FROM collaborator_time_schedules WHERE teacher_id = ?");
            $st->execute([$teacherId]);
            while ($r = $st->fetch(PDO::FETCH_ASSOC)) {
                $map[(int)$r['weekday']] = [
                    'start'        => $r['start_time'],
                    'end'          => $r['end_time'],
                    'end_next_day' => (int)($r['end_next_day'] ?? 0),
                    'break'        => (int)($r['break_minutes'] ?? 0),
                ];
            }
        } else {
            $st = $pdo->prepare("SELECT weekday, classes_count, class_minutes
                                 FROM teacher_schedules WHERE teacher_id = ?");
            $st->execute([$teacherId]);
            while ($r = $st->fetch(PDO::FETCH_ASSOC)) {
                $map[(int)$r['weekday']] = [
                    'cc' => (int)$r['classes_count'],
                    'cm' => (int)$r['class_minutes'],
                ];
            }
        }
        return $map;
    }
}

if (!function_exists('report_monthly_totals')) {
    /**
     * Totais do RELATÓRIO MENSAL (espelha reports.php).
     *
     * Regra de `expected`: schedule map para os dias do período, exceto
     * feriados (calendar_exceptions); licença paga zera expected.
     * Overtime: query inline em overtime_requests (request_date + approved_minutes),
     * DIFERENTE do financeiro (que usa calculate_approved_overtime).
     *
     * @param array $teacher precisa: id, created_at, schedule_mode
     * @return array{expected_min:int,worked_min:int,saldo_min:int,absences:int,
     *               overtime_min:int,punctual_days:int,worked_days:int,punctual_pct:?float}
     */
    function report_monthly_totals(PDO $pdo, array $teacher, DateTime $periodStart, DateTime $periodEnd, int $tolMin = 10): array {
        $teacherId = (int)$teacher['id'];
        $mode = $teacher['schedule_mode'] ?? 'classes';
        $scheduleMap = _report_load_schedule_map($pdo, $teacherId, $mode);

        // Feriados e recessos da rede: sem jornada prevista, logo sem falta
        $holidays = get_holidays_in_period($pdo, $periodStart->format('Y-m-d'), $periodEnd->format('Y-m-d'), null);

        // Timeline diária
        $totalExpectedMin = 0;
        $daily = [];
        $dt = clone $periodStart;
        while ($dt <= $periodEnd) {
            $dateStr = $dt->format('Y-m-d');
            $w = (int)$dt->format('w');
            $exp = 0;
            $startTimeForDay = null;
            if (isset($scheduleMap[$w]) && !isset($holidays[$dateStr])) {
                if ($mode === 'classes') {
                    $exp = ($scheduleMap[$w]['cc'] ?? 0) * ($scheduleMap[$w]['cm'] ?? 0);
                } elseif ($mode === 'time') {
                    $start = $scheduleMap[$w]['start'] ?? null;
                    $end   = $scheduleMap[$w]['end'] ?? null;
                    $break = $scheduleMap[$w]['break'] ?? 0;
                    $endNext = (int)($scheduleMap[$w]['end_next_day'] ?? 0);
                    $startTimeForDay = $start;
                    if ($start && $end) {
                        $win = compute_schedule_window([
                            'start_time'    => $start,
                            'end_time'      => $end,
                            'end_next_day'  => $endNext,
                            'break_minutes' => $break,
                        ], $dateStr);
                        if ($win) $exp = max(0, (int)(($win['end']->getTimestamp() - $win['start']->getTimestamp()) / 60) - $win['breakMin']);
                    }
                }
            }
            $daily[$dateStr] = [
                'expectedMin' => $exp,
                'workedMin'   => 0,
                'hasItems'    => false,
                'startTime'   => $startTimeForDay,
                'firstInMin'  => null,
            ];
            $totalExpectedMin += $exp;
            $dt = $dt->modify('+1 day');
        }

        // Licenças aprovadas: paga → expected = 0
        $leavesByDay = [];
        $stL = $pdo->prepare("SELECT l.*, lt.paid FROM leaves l JOIN leave_types lt ON lt.id = l.type_id
                              WHERE l.teacher_id = ? AND l.approved = 1 AND l.end_date >= ? AND l.start_date <= ?");
        $stL->execute([$teacherId, $periodStart->format('Y-m-d'), $periodEnd->format('Y-m-d')]);
        while ($lv = $stL->fetch(PDO::FETCH_ASSOC)) {
            $d0 = new DateTime($lv['start_date']); $d1 = new DateTime($lv['end_date']);
            for ($d = clone $d0; $d <= $d1; $d = $d->modify('+1 day')) {
                $leavesByDay[$d->format('Y-m-d')][] = $lv;
            }
        }

        // Ponto aprovado
        $st = $pdo->prepare("
            SELECT date, check_in, check_out
            FROM attendance
            WHERE teacher_id = ? AND date BETWEEN ? AND ? AND approved = 1
            ORDER BY date ASC, check_in ASC
        ");
        $st->execute([$teacherId, $periodStart->format('Y-m-d'), $periodEnd->format('Y-m-d')]);
        while ($row = $st->fetch(PDO::FETCH_ASSOC)) {
            $dateStr = $row['date'];
            if (!isset($daily[$dateStr])) continue;
            $worked = 0;
            if (!empty($row['check_in']) && !empty($row['check_out'])) {
                $in = new DateTime($row['check_in']);
                $out = new DateTime($row['check_out']);
                if ($out > $in) $worked = (int) round(($out->getTimestamp() - $in->getTimestamp()) / 60);
            }
            $daily[$dateStr]['workedMin'] += $worked;
            $daily[$dateStr]['hasItems'] = true;
            if (!empty($row['check_in'])) {
                $tIn = new DateTime($row['check_in']);
                $minOfDay = (int)$tIn->format('H') * 60 + (int)$tIn->format('i');
                $cur = $daily[$dateStr]['firstInMin'];
                if ($cur === null || $minOfDay < $cur) $daily[$dateStr]['firstInMin'] = $minOfDay;
            }
        }

        // Ajusta expected por licenças pagas
        foreach ($daily as $k => &$d) {
            foreach ($leavesByDay[$k] ?? [] as $lv) {
                if ((int)$lv['paid'] === 1) {
                    $totalExpectedMin -= $d['expectedMin'];
                    $d['expectedMin'] = 0;
                    break;
                }
            }
        }
        unset($d);

        $totalWorkedMin = array_sum(array_column($daily, 'workedMin'));
        $saldo = $totalWorkedMin - $totalExpectedMin;

        // Faltas / pontualidade
        $teacherStartDate = isset($teacher['created_at']) ? date('Y-m-d', strtotime($teacher['created_at'])) : '1900-01-01';
        $today = date('Y-m-d');
        $totalAbsences = 0; $daysWorked = 0; $daysPunctual = 0;
        foreach ($daily as $date => $info) {
            $hasItems = !empty($info['hasItems']);
            $expMin = (int)$info['expectedMin'];
            $isLeave = !empty($leavesByDay[$date]);
            if (!$hasItems && $expMin > 0 && $date <= $today && $date >= $teacherStartDate && !$isLeave) {
                $totalAbsences++;
            }
            if ($hasItems) {
                $daysWorked++;
                if ($info['startTime'] && $info['firstInMin'] !== null) {
                    $startMin = (int)substr($info['startTime'], 0, 2) * 60 + (int)substr($info['startTime'], 3, 2);
                    if ($info['firstInMin'] <= $startMin + $tolMin) $daysPunctual++;
                }
            }
        }
        $punctualPct = $daysWorked > 0 ? round(($daysPunctual / $daysWorked) * 100, 1) : null;

        // Horas extras aprovadas (mesma query do mensal individual)
        $totalOvertimeMin = 0;
        try {
            $stOt = $pdo->prepare("
                SELECT COALESCE(SUM(approved_minutes), 0) AS m
                FROM overtime_requests
                WHERE teacher_id = ? AND status = 'approved'
                  AND request_date BETWEEN ? AND ?
            ");
            $stOt->execute([$teacherId, $periodStart->format('Y-m-d'), $periodEnd->format('Y-m-d')]);
            $totalOvertimeMin = (int)$stOt->fetchColumn();
        } catch (Throwable $_) { /* colunas podem não existir */ }

        return [
            'expected_min'  => (int)$totalExpectedMin,
            'worked_min'    => (int)$totalWorkedMin,
            'saldo_min'     => (int)$saldo,
            'absences'      => (int)$totalAbsences,
            'overtime_min'  => (int)$totalOvertimeMin,
            'punctual_days' => (int)$daysPunctual,
            'worked_days'   => (int)$daysWorked,
            'punctual_pct'  => $punctualPct,
        ];
    }
}

if (!function_exists('report_financial_totals')) {
    /**
     * Totais do RELATÓRIO FINANCEIRO (espelha reports_financial.php).
     *
     * Regra de `expected`: apenas em dias úteis (is_working_day + feriados);
     * modo 'time' inline (sem end_next_day); licença paga zera expected.
     * Overtime via calculate_approved_overtime + calculate_overtime_payment.
     * Respeita teacher_uses_period_system (aí delta=0, sem extras/descontos auto).
     *
     * @param array $teacher precisa: id, created_at, base_salary, schedule_mode
     * @param array|null $holidays resultado de get_holidays_in_period (para 1 query fora do loop)
     */
    function report_financial_totals(PDO $pdo, array $teacher, DateTime $periodStart, DateTime $periodEnd, ?array $holidays = null): array {
        $teacherId = (int)$teacher['id'];
        $mode = $teacher['schedule_mode'] ?? 'classes';
        $baseSalary = (float)($teacher['base_salary'] ?? 0);
        $scheduleMap = _report_load_schedule_map($pdo, $teacherId, $mode);

        if ($holidays === null) {
            $holidays = get_holidays_in_period($pdo, $periodStart->format('Y-m-d'), $periodEnd->format('Y-m-d'), null);
        }

        // Timeline diária (expected só em dias úteis)
        $daily = [];
        $dt = clone $periodStart;
        while ($dt <= $periodEnd) {
            $dateStr = $dt->format('Y-m-d');
            $w = (int)$dt->format('w');
            $expectedMin = 0;
            $isWorkday = is_working_day($pdo, $dateStr, null);
            if ($isWorkday) {
                if ($mode === 'classes') {
                    $cc = (int)($scheduleMap[$w]['cc'] ?? 0);
                    $cm = (int)($scheduleMap[$w]['cm'] ?? 0);
                    $expectedMin = $cc * $cm;
                } else {
                    $start = $scheduleMap[$w]['start'] ?? null;
                    $end   = $scheduleMap[$w]['end'] ?? null;
                    $break = (int)($scheduleMap[$w]['break'] ?? 0);
                    if ($start && $end) {
                        $s = DateTime::createFromFormat('H:i:s', $start) ?: DateTime::createFromFormat('H:i', $start);
                        $e = DateTime::createFromFormat('H:i:s', $end)   ?: DateTime::createFromFormat('H:i', $end);
                        if ($s && $e) {
                            if ($e <= $s) $e = (clone $e)->modify('+1 day');
                            $expectedMin = max(0, (int)(($e->getTimestamp() - $s->getTimestamp()) / 60) - $break);
                        }
                    }
                }
            }
            $daily[$dateStr] = [
                'expected' => $expectedMin,
                'worked'   => 0,
                'holiday'  => $holidays[$dateStr] ?? null,
                'leaves'   => [],
            ];
            $dt = $dt->modify('+1 day');
        }

        // Licenças aprovadas
        $stL = $pdo->prepare("SELECT l.*, lt.paid FROM leaves l JOIN leave_types lt ON lt.id = l.type_id
                              WHERE l.teacher_id = ? AND l.approved = 1 AND l.end_date >= ? AND l.start_date <= ?");
        $stL->execute([$teacherId, $periodStart->format('Y-m-d'), $periodEnd->format('Y-m-d')]);
        while ($lv = $stL->fetch(PDO::FETCH_ASSOC)) {
            $d0 = new DateTime($lv['start_date']); $d1 = new DateTime($lv['end_date']);
            for ($d = clone $d0; $d <= $d1; $d = $d->modify('+1 day')) {
                $k = $d->format('Y-m-d');
                if (!isset($daily[$k])) continue;
                $daily[$k]['leaves'][] = ['paid' => (int)$lv['paid']];
                if ((int)$lv['paid'] === 1) $daily[$k]['expected'] = 0;
            }
        }

        // Ponto aprovado
        $st = $pdo->prepare("
            SELECT date, check_in, check_out
            FROM attendance
            WHERE teacher_id = ? AND date BETWEEN ? AND ? AND approved = 1
            ORDER BY date ASC, id ASC
        ");
        $st->execute([$teacherId, $periodStart->format('Y-m-d'), $periodEnd->format('Y-m-d')]);
        while ($r = $st->fetch(PDO::FETCH_ASSOC)) {
            $d = $r['date'];
            if (!isset($daily[$d])) continue;
            $worked = 0;
            if (!empty($r['check_in']) && !empty($r['check_out'])) {
                $in = new DateTime($r['check_in']);
                $out = new DateTime($r['check_out']);
                if ($out > $in) $worked = (int)(($out->getTimestamp() - $in->getTimestamp()) / 60);
            }
            $daily[$d]['worked'] += $worked;
        }

        // Pendentes (afeta "pronto para pagamento")
        $stP = $pdo->prepare("SELECT COUNT(*) FROM attendance
                              WHERE teacher_id = ? AND date BETWEEN ? AND ? AND approved IS NULL");
        $stP->execute([$teacherId, $periodStart->format('Y-m-d'), $periodEnd->format('Y-m-d')]);
        $pendingCount = (int)$stP->fetchColumn();

        $totalExpected = array_sum(array_column($daily, 'expected'));
        $totalWorked   = array_sum(array_column($daily, 'worked'));

        $usesPeriodSystem = teacher_uses_period_system($teacherId);

        // Cálculos financeiros
        $deltaMin = 0; $extrasMin = 0; $deficitMin = 0; $extraPay = 0.0; $discountPay = 0.0;
        $minuteValue = ($totalExpected > 0) ? ($baseSalary / (float)$totalExpected) : 0.0;

        if (!$usesPeriodSystem) {
            $deltaMin = $totalWorked - $totalExpected;
            $extrasMin = max(0, $deltaMin);
            $deficitMin = max(0, -$deltaMin);
            $extraPay = $extrasMin * $minuteValue * 1.5;
            $discountPay = $deficitMin * $minuteValue * 1.0;
        }

        $approvedOvertime = calculate_approved_overtime($teacherId, $periodStart->format('Y-m-d'), $periodEnd->format('Y-m-d'));
        $overtimeMinutes = $approvedOvertime['total_minutes'];
        $overtimeMultiplier = (float)get_overtime_setting('multiplier', '1.5');
        $overtimePay = calculate_overtime_payment($overtimeMinutes, $baseSalary, $totalExpected, $overtimeMultiplier);

        $totalToReceive = $baseSalary + $overtimePay + $extraPay - $discountPay;

        // Faltas
        $today = date('Y-m-d');
        $teacherStartDate = isset($teacher['created_at']) ? date('Y-m-d', strtotime($teacher['created_at'])) : '1900-01-01';
        $totalAbsences = 0;
        foreach ($daily as $d => $v) {
            if ($v['expected'] > 0 && $v['worked'] == 0 && $d <= $today && $d >= $teacherStartDate && empty($v['holiday']) && empty($v['leaves'])) {
                $totalAbsences++;
            }
        }

        $hasLeaves = false;
        foreach ($daily as $v) { if (!empty($v['leaves'])) { $hasLeaves = true; break; } }
        $readyForPayment = $pendingCount === 0 && ($totalAbsences === 0 || $hasLeaves);

        return [
            'base_salary'        => $baseSalary,
            'expected_min'       => (int)$totalExpected,
            'worked_min'         => (int)$totalWorked,
            'delta_min'          => (int)$deltaMin,
            'minute_value'       => (float)$minuteValue,
            'extras_min'         => (int)$extrasMin,
            'extra_pay'          => (float)$extraPay,
            'deficit_min'        => (int)$deficitMin,
            'discount_pay'       => (float)$discountPay,
            'overtime_min'       => (int)$overtimeMinutes,
            'overtime_pay'       => (float)$overtimePay,
            'overtime_multiplier'=> (float)$overtimeMultiplier,
            'total_to_receive'   => (float)$totalToReceive,
            'absences'           => (int)$totalAbsences,
            'pending_count'      => (int)$pendingCount,
            'uses_period_system' => (bool)$usesPeriodSystem,
            'ready_for_payment'  => (bool)$readyForPayment,
        ];
    }
}
