<?php

namespace App\Services\Attendance;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use InvalidArgumentException;

class WorkModeSummaryCalculator
{
    /**
     * @param  list<array{started_at_utc: DateTimeInterface|string, ended_at_utc: DateTimeInterface|string}>  $sessions
     * @param  list<array{started_at_utc: DateTimeInterface|string, ended_at_utc: DateTimeInterface|string}>  $breaks
     * @param  list<array{mode: string, started_at_utc: DateTimeInterface|string, ended_at_utc: DateTimeInterface|string}>  $modes
     * @param  list<array{activity_state: string, started_at_utc: DateTimeInterface|string, ended_at_utc: DateTimeInterface|string, client_end_reason?: string|null}>  $activity
     * @return array<string, mixed>
     */
    public function calculateActivity(
        array $sessions,
        array $breaks,
        array $modes,
        array $activity,
        ?string $scheduleStartUtc,
        ?string $scheduleEndUtc,
        int $approvedOvertimeMinutes,
        int $idleThresholdSeconds = 300,
    ): array
    {
        if ($approvedOvertimeMinutes < 0 || $idleThresholdSeconds < 1 || ($scheduleStartUtc === null) !== ($scheduleEndUtc === null)) {
            throw new InvalidArgumentException('Activity summary inputs are invalid.');
        }

        $convert = static function (array $rows, ?string $stateKey = null, ?string $endReasonKey = null): array {
            $ranges = [];
            foreach ($rows as $row) {
                $start = CarbonImmutable::parse($row['started_at_utc'])->utc()->getPreciseTimestamp(6);
                $end = CarbonImmutable::parse($row['ended_at_utc'])->utc()->getPreciseTimestamp(6);
                if ($end <= $start) {
                    throw new InvalidArgumentException('An activity interval has invalid boundaries.');
                }
                $ranges[] = [
                    $start,
                    $end,
                    $stateKey === null ? null : (string) ($row[$stateKey] ?? 'unknown'),
                    $endReasonKey === null ? null : (string) ($row[$endReasonKey] ?? ''),
                ];
            }

            return $ranges;
        };

        $work = $convert($sessions);
        $rest = $convert($breaks);
        $workModes = $convert($modes, 'mode');
        $computer = $convert($activity, 'activity_state');
        $connectivity = $convert($activity, 'connection_state');
        $policyReasonRanges = $convert(array_map(static function (array $row): array {
            $countable = ($row['policy_countable'] ?? false) === true;
            $reason = trim((string) ($row['policy_count_reason'] ?? ''));

            return [...$row, 'policy_reason' => $countable ? 'POLICY_COUNTABLE' : ($reason === '' ? 'POLICY_DECISION_MISSING' : $reason)];
        }, $activity), 'policy_reason');
        $countableActivity = $convert(array_values(array_filter(
            $activity,
            static fn (array $row): bool => ($row['policy_countable'] ?? false) === true,
        )), 'policy_countable');
        $schedule = $scheduleStartUtc === null ? [] : $convert([['started_at_utc' => $scheduleStartUtc, 'ended_at_utc' => $scheduleEndUtc]]);

        // The companion starts reporting idle only after the configured no-input
        // threshold. Preserve the immutable source intervals, but project the
        // preceding threshold window as observed idle once an idle transition is
        // confirmed. Never infer across a session/mode/break, connectivity gap,
        // or ambiguous activity overlap.
        $connectedActive = $convert(array_values(array_filter($activity, static fn (array $row): bool =>
            ($row['activity_state'] ?? null) === 'system_active' && ($row['connection_state'] ?? null) === 'connected')), null, 'client_end_reason');
        $connectedIdle = $convert(array_values(array_filter($activity, static fn (array $row): bool =>
            ($row['activity_state'] ?? null) === 'system_idle' && ($row['connection_state'] ?? null) === 'connected')), null, 'client_end_reason');
        $retroactiveIdle = $this->retroactiveIdleRanges(
            $connectedActive,
            $connectedIdle,
            $computer,
            $connectivity,
            $work,
            $rest,
            $workModes,
            $idleThresholdSeconds,
        );
        $boundaries = [];
        foreach ([$work, $rest, $workModes, $computer, $connectivity, $countableActivity, $policyReasonRanges, $schedule, $retroactiveIdle] as $ranges) {
            foreach ($ranges as [$start, $end]) {
                $boundaries[$start] = true;
                $boundaries[$end] = true;
            }
        }
        $points = array_keys($boundaries);
        sort($points, SORT_NUMERIC);
        $covers = static function (array $ranges, int $start, int $end): bool {
            foreach ($ranges as [$from, $to]) {
                if ($from <= $start && $to >= $end) {
                    return true;
                }
            }

            return false;
        };
        $states = static function (array $ranges, int $start, int $end): array {
            $found = [];
            foreach ($ranges as [$from, $to, $state]) {
                if ($from <= $start && $to >= $end) {
                    $found[$state] = true;
                }
            }

            return array_keys($found);
        };

        $gross = $net = $breakSeconds = $system = $nonSystem = $active = $idle = $offline = $regular = 0;
        $observedActive = $observedIdle = $observedOffline = $policyUnverified = 0;
        $policyExclusionReasons = [];
        for ($index = 1; $index < count($points); $index++) {
            $start = (int) $points[$index - 1];
            $end = (int) $points[$index];
            if (! $covers($work, $start, $end)) {
                continue;
            }
            $duration = $end - $start;
            $gross += $duration;
            if ($covers($rest, $start, $end)) {
                $breakSeconds += $duration;

                continue;
            }
            $net += $duration;
            if ($schedule !== [] && $covers($schedule, $start, $end)) {
                $regular += $duration;
            }
            $mode = $states($workModes, $start, $end);
            if ($mode === ['NON_SYSTEM_WORK']) {
                $nonSystem += $duration;
            } elseif ($mode === ['SYSTEM_WORK']) {
                $connection = $states($connectivity, $start, $end);
                $isIdleBackfill = $covers($retroactiveIdle, $start, $end);
                if ($connection === ['offline']) {
                    $observedOffline += $duration;
                    if ($covers($countableActivity, $start, $end)) {
                        $system += $duration;
                        $offline += $duration;
                    } else {
                        $policyUnverified += $duration;
                        $this->addPolicyExclusionReason($policyExclusionReasons, $states($policyReasonRanges, $start, $end), $duration);
                    }
                } elseif ($connection === ['connected'] || ($connection === [] && $isIdleBackfill)) {
                    $telemetry = $states($computer, $start, $end);
                    if ($telemetry === ['system_active'] || ($telemetry === [] && $isIdleBackfill)) {
                        if ($isIdleBackfill) {
                            $observedIdle += $duration;
                        } else {
                            $observedActive += $duration;
                        }
                        if ($covers($countableActivity, $start, $end)) {
                            $system += $duration;
                            if ($isIdleBackfill) {
                                $idle += $duration;
                            } else {
                                $active += $duration;
                            }
                        } else {
                            $policyUnverified += $duration;
                            $this->addPolicyExclusionReason($policyExclusionReasons, $states($policyReasonRanges, $start, $end), $duration);
                        }
                    } elseif ($telemetry === ['system_idle']) {
                        $observedIdle += $duration;
                        if ($covers($countableActivity, $start, $end)) {
                            $system += $duration;
                            $idle += $duration;
                        } else {
                            $policyUnverified += $duration;
                            $this->addPolicyExclusionReason($policyExclusionReasons, $states($policyReasonRanges, $start, $end), $duration);
                        }
                    }
                }
            }
        }

        $seconds = static fn (int $microseconds): int => intdiv($microseconds, 1_000_000);
        $policyExclusionReasons = array_map($seconds, $policyExclusionReasons);

        return [
            'gross_recorded_seconds' => $seconds($gross),
            'net_recorded_seconds' => $seconds($net),
            'break_seconds' => $seconds($breakSeconds),
            'system_work_seconds' => $seconds($system),
            'system_active_seconds' => $seconds($active),
            'system_idle_seconds' => $seconds($idle),
            'offline_seconds' => $seconds($offline),
            'observed_system_active_seconds' => $seconds($observedActive),
            'observed_system_idle_seconds' => $seconds($observedIdle),
            'observed_offline_seconds' => $seconds($observedOffline),
            'observed_unclassified_seconds' => $seconds($net - $nonSystem - $observedActive - $observedIdle - $observedOffline),
            'policy_unverified_seconds' => $seconds($policyUnverified),
            'policy_exclusion_reasons' => $policyExclusionReasons,
            'declared_non_system_seconds' => $seconds($nonSystem),
            'unknown_or_unverified_seconds' => $seconds($net - $nonSystem - $active - $idle - $offline),
            'regular_work_seconds' => $schedule === [] ? null : $seconds($regular),
            'recorded_outside_schedule_seconds' => $schedule === [] ? null : $seconds($net - $regular),
            'approved_overtime_seconds' => $approvedOvertimeMinutes * 60,
        ];
    }

    /** @param list<array{0: int, 1: int, 2: string|null, 3: string|null}> $connectedActive
     *  @param list<array{0: int, 1: int, 2: string|null, 3: string|null}> $connectedIdle
     *  @param list<array{0: int, 1: int, 2: string|null}> $computer
     *  @param list<array{0: int, 1: int, 2: string|null}> $connectivity
     *  @param list<array{0: int, 1: int}> $sessions
     *  @param list<array{0: int, 1: int}> $breaks
     *  @param list<array{0: int, 1: int, 2: string|null}> $modes
     *  @return list<array{0: int, 1: int}>
     */
    private function retroactiveIdleRanges(
        array $connectedActive,
        array $connectedIdle,
        array $computer,
        array $connectivity,
        array $sessions,
        array $breaks,
        array $modes,
        int $idleThresholdSeconds,
    ): array {
        $thresholdMicros = $idleThresholdSeconds * 1_000_000;
        $continuityGapMicros = 6_000_000;
        $checkpointReasons = [
            'authorization_renewal_checkpoint',
            'authorization_renewed',
            'classification_changed',
            'heartbeat_checkpoint',
            'segment_limit',
            'synchronization_checkpoint',
        ];
        $ranges = [];
        foreach ($connectedIdle as [$idleStart]) {
            $candidateStart = $idleStart - $thresholdMicros;
            $hasActivityBarrier = false;
            foreach ($computer as [$from, $to, $state]) {
                if ($state !== 'system_active' && $from < $idleStart && $to > $candidateStart) {
                    $hasActivityBarrier = true;
                    break;
                }
            }
            if (! $hasActivityBarrier) {
                foreach ($connectivity as [$from, $to, $state]) {
                    if ($state !== 'connected' && $from < $idleStart && $to > $candidateStart) {
                        $hasActivityBarrier = true;
                        break;
                    }
                }
            }
            if (! $this->containedByRange($candidateStart, $idleStart, $sessions)
                || ! $this->containedByMode($candidateStart, $idleStart, $modes, 'SYSTEM_WORK')
                || $this->overlapsAnyRange($candidateStart, $idleStart, $breaks)
                || $hasActivityBarrier
                || ! $this->continuouslyCoveredBy($candidateStart, $idleStart, $connectedActive, $continuityGapMicros, $checkpointReasons)) {
                continue;
            }
            $ranges[] = [$candidateStart, $idleStart];
        }

        return $ranges;
    }

    /** @param list<array{0: int, 1: int}> $ranges */
    private function containedByRange(int $start, int $end, array $ranges): bool
    {
        foreach ($ranges as [$from, $to]) {
            if ($from <= $start && $to >= $end) {
                return true;
            }
        }

        return false;
    }

    /** @param list<array{0: int, 1: int, 2: string|null}> $ranges */
    private function containedByMode(int $start, int $end, array $ranges, string $mode): bool
    {
        foreach ($ranges as [$from, $to, $state]) {
            if ($state === $mode && $from <= $start && $to >= $end) {
                return true;
            }
        }

        return false;
    }

    /** @param list<array{0: int, 1: int}> $ranges */
    private function overlapsAnyRange(int $start, int $end, array $ranges): bool
    {
        foreach ($ranges as [$from, $to]) {
            if ($from < $end && $to > $start) {
                return true;
            }
        }

        return false;
    }

    /** @param list<array{0: int, 1: int, 2: string|null, 3: string|null}> $ranges
     *  @param list<string> $checkpointReasons
     */
    private function continuouslyCoveredBy(int $start, int $end, array $ranges, int $continuityGapMicros, array $checkpointReasons): bool
    {
        $clipped = [];
        foreach ($ranges as [$from, $to, , $endReason]) {
            if ($from < $end && $to > $start) {
                $clipped[] = [max($from, $start), min($to, $end), $endReason];
            }
        }
        usort($clipped, static fn (array $left, array $right): int => $left[0] <=> $right[0]);
        $coveredUntil = $start;
        $previousEndReason = null;
        foreach ($clipped as [$from, $to, $endReason]) {
            if ($from > $coveredUntil) {
                $gap = $from - $coveredUntil;
                if ($gap > $continuityGapMicros || ! in_array($previousEndReason, $checkpointReasons, true)) {
                    return false;
                }
            }
            $coveredUntil = max($coveredUntil, $to);
            $previousEndReason = $endReason;
            if ($coveredUntil >= $end) {
                return true;
            }
        }

        return false;
    }

    /** @param array<string, int> $totals
     *  @param list<string> $reasons
     */
    private function addPolicyExclusionReason(array &$totals, array $reasons, int $duration): void
    {
        $reasons = array_values(array_filter($reasons, static fn (string $reason): bool => $reason !== 'POLICY_COUNTABLE'));
        $reason = $reasons[0] ?? 'POLICY_DECISION_MISSING';
        $totals[$reason] = ($totals[$reason] ?? 0) + $duration;
    }

    /**
     * @param  list<array{started_at_utc: DateTimeInterface|string, ended_at_utc: DateTimeInterface|string}>  $sessions
     * @param  list<array{started_at_utc: DateTimeInterface|string, ended_at_utc: DateTimeInterface|string}>  $breaks
     * @param  list<array{mode: string, started_at_utc: DateTimeInterface|string, ended_at_utc: DateTimeInterface|string}>  $intervals
     * @return array{recorded_work_seconds: int, break_seconds: int, system_work_seconds: int, declared_non_system_seconds: int, unclassified_seconds: int, computer_idle_excluded_seconds: int, verified_productivity_seconds: null}
     */
    public function calculate(array $sessions, array $breaks, array $intervals): array
    {
        $work = $this->ranges($sessions);
        $rest = $this->ranges($breaks);
        $modes = $this->ranges($intervals);
        foreach ([...$rest, ...$modes] as [$start, $end]) {
            if (! $this->containedBy($start, $end, $work)) {
                throw new InvalidArgumentException('An interval falls outside a completed attendance session.');
            }
        }
        foreach ($modes as [$start, $end]) {
            foreach ($rest as [$breakStart, $breakEnd]) {
                if ($start < $breakEnd && $breakStart < $end) {
                    throw new InvalidArgumentException('Work-mode time overlaps a break.');
                }
            }
        }
        $recorded = $this->seconds($work) - $this->seconds($rest);
        $system = 0;
        $declared = 0;
        foreach ($intervals as $interval) {
            $duration = CarbonImmutable::parse($interval['ended_at_utc'])->utc()->getTimestamp()
                - CarbonImmutable::parse($interval['started_at_utc'])->utc()->getTimestamp();
            if ($interval['mode'] === 'SYSTEM_WORK') {
                $system += $duration;
            } elseif ($interval['mode'] === 'NON_SYSTEM_WORK') {
                $declared += $duration;
            } else {
                throw new InvalidArgumentException('Unsupported work-mode classification.');
            }
        }
        if ($system + $declared > $recorded) {
            throw new InvalidArgumentException('Classified work exceeds recorded attendance time.');
        }

        return [
            'recorded_work_seconds' => $recorded,
            'break_seconds' => $this->seconds($rest),
            'system_work_seconds' => $system,
            'declared_non_system_seconds' => $declared,
            'unclassified_seconds' => $recorded - $system - $declared,
            'computer_idle_excluded_seconds' => $declared,
            'verified_productivity_seconds' => null,
        ];
    }

    /** @param list<array{started_at_utc: DateTimeInterface|string, ended_at_utc: DateTimeInterface|string}> $rows
     * @return list<array{0: int, 1: int}>
     */
    private function ranges(array $rows): array
    {
        $ranges = [];
        foreach ($rows as $row) {
            $start = CarbonImmutable::parse($row['started_at_utc'])->utc()->getTimestamp();
            $end = CarbonImmutable::parse($row['ended_at_utc'])->utc()->getTimestamp();
            if ($end <= $start) {
                throw new InvalidArgumentException('An interval has invalid boundaries.');
            }
            $ranges[] = [$start, $end];
        }
        usort($ranges, static fn (array $left, array $right): int => $left[0] <=> $right[0]);
        $previousEnd = null;
        foreach ($ranges as [$start, $end]) {
            if ($previousEnd !== null && $start < $previousEnd) {
                throw new InvalidArgumentException('Overlapping intervals cannot be counted twice.');
            }
            $previousEnd = $end;
        }

        return $ranges;
    }

    /** @param list<array{0: int, 1: int}> $ranges */
    private function seconds(array $ranges): int
    {
        return array_sum(array_map(static fn (array $range): int => $range[1] - $range[0], $ranges));
    }

    /** @param list<array{0: int, 1: int}> $ranges */
    private function containedBy(int $start, int $end, array $ranges): bool
    {
        foreach ($ranges as [$outerStart, $outerEnd]) {
            if ($start >= $outerStart && $end <= $outerEnd) {
                return true;
            }
        }

        return false;
    }
}
