<?php

namespace App\Services;

final class SecurityBehavior
{
    public function __construct(private SecurityWindows $windows = new SecurityWindows) {}

    private const ACCOUNT = ['auth.login_success', 'auth.login_failed', 'auth.lockout', 'auth.mfa_failed', 'user.permission_changed', 'auth.password_reset', 'session.invalidated'];

    private const SOURCE = ['missing', 'auth.login_failed', 'authorization.denied', 'api.rate_limited'];

    public static function keys(string $scope, ?string $actor, ?string $subject, string $event): array
    {
        $keys = [];
        if ($subject && in_array($event, self::ACCOUNT, true)) {
            $keys[] = $scope.':account:'.$subject;
        }
        if ($actor && in_array($event, self::SOURCE, true)) {
            $keys[] = $scope.':source:'.$actor;
        }

        return $keys;
    }

    /** A missing address never becomes one shared visitor. Independent subject and source windows. */
    public function evaluate(string $scope, ?string $actor, ?string $subject, string $event, ?string $path, bool $corroborated, string $mode, ?int $occurred = null, ?string $trace = null): ?array
    {
        $limit = match ($mode) {
            'strict' => 6, 'conservative' => 16, default => 10
        };
        $result = null;
        $now = now()->timestamp;
        $occurred ??= $now;
        $sourceOnly = $event !== 'auth.login_failed' && in_array($event, self::SOURCE, true);
        if ($occurred <= $now - ($sourceOnly ? 60 : 300) || $occurred > $now + 30) {
            return null;
        }
        $now = min($occurred, $now);
        $mirror = $trace && in_array($event, ['authorization.denied', 'api.rate_limited'], true)
            ? hash('sha256', $trace) : null;
        $sample = [$now, $event, $subject, $path, $corroborated, $mirror,
            $event === 'missing' && $trace ? substr($trace, 0, 32) : null];
        $byAccount = in_array($event, self::ACCOUNT, true);
        if ($subject && $byAccount) {
            $result = $this->window($scope.':account:'.$subject, $sample, function ($history) use ($event, $limit) {
                $failures = $mfa = 0;
                $suspect = false;
                foreach ($history as [, $kind]) {
                    if ($kind === 'auth.login_failed') {
                        $failures++;
                    }
                    if ($kind === 'auth.mfa_failed') {
                        $mfa++;
                    }
                    if ($kind === 'auth.login_success') {
                        $suspect = $failures >= $limit || $mfa >= max(4, (int) ceil($limit / 2));
                        $failures = $mfa = 0;
                    }
                    if (in_array($kind, ['session.invalidated', 'auth.password_reset'], true)) {
                        $failures = $mfa = 0;
                        $suspect = false;
                    }
                }
                if ($suspect && $event === 'user.permission_changed') {
                    return ['privilege_change', 100, 'Repeated failures, successful sign-in and a permission change for the same account within five minutes.'];
                }
                if ($suspect && $event === 'auth.login_success') {
                    return ['sign_in', 80, 'Successful sign-in after a burst of failed challenges on this account.'];
                }
                if ($event === 'auth.mfa_failed' && $mfa >= max(4, (int) ceil($limit / 2))) {
                    return ['mfa', 70, "$mfa failed MFA challenges on one account in five minutes."];
                }
                if (in_array($event, ['auth.login_failed', 'auth.lockout'], true) && $failures >= $limit) {
                    return ['login_burst', $event === 'auth.lockout' ? 75 : 50, "$failures failed sign-ins on one account within five minutes."];
                }

                return null;
            });
        }
        if (! $actor || ! in_array($event, self::SOURCE, true)) {
            return $result;
        }
        $source = $this->window($scope.':source:'.$actor, $sample, function ($history) use ($limit, $event, $now) {
            $accounts = $paths = $denials = [];
            $failed = $evidence = $limited = 0;
            foreach ($history as [$time,$kind,$account,$target,$signal]) {
                if ($kind === 'auth.login_failed') {
                    $failed++;
                    if ($account) {
                        $accounts[$account] = true;
                    }
                }
                if ($time <= $now - 60) {
                    continue;
                }
                if ($kind === 'missing' && $target) {
                    $paths[$target] = true;
                    if ($signal) {
                        $evidence++;
                    }
                }
                if ($kind === 'authorization.denied' && $target) {
                    $denials[$target] = true;
                }
                if ($kind === 'api.rate_limited') {
                    $limited++;
                }
            }
            if ($event === 'missing' && count($paths) >= $limit && $evidence >= 2) {
                // Keep references only. A removed request must also disappear from the evidence.
                $recent = array_filter($history, fn ($row) => $row[0] > $now - 60 && $row[1] === 'missing' && ! empty($row[6]));

                return ['scanner', 65, count($paths).' distinct missing paths in one minute with additional scan indicators.',
                    array_slice(array_values(array_unique(array_column($recent, 6))), -20)];
            }
            if ($event === 'auth.login_failed' && $failed >= $limit && count($accounts) >= 5) {
                return ['multi_account', 75, "$failed failed sign-ins across ".count($accounts).' accounts in five minutes.'];
            }
            if (in_array($event, ['authorization.denied', 'api.rate_limited'], true) && $limited >= 3 && count($denials) >= max(4, (int) ceil($limit / 2))) {
                return ['access_burst', 70, 'Rate limiting and access denials across '.count($denials).' distinct paths in one minute.'];
            }

            return null;
        });

        return ($source[1] ?? 0) > ($result[1] ?? 0) ? $source : $result;
    }

    private function window(string $key, array $sample, callable $evaluate): ?array
    {
        return $this->windows->change($key, 300, function (array &$history) use ($sample, $evaluate) {
            $cutoff = now()->timestamp - 300;
            $history = array_filter($history, static fn ($row) => $row[0] > $cutoff);
            if ($sample[5] !== null) {
                foreach ($history as $i => $prior) {
                    if ($prior[5] !== $sample[5] || $prior[1] !== $sample[1]) {
                        continue;
                    }
                    // A later HTTP record can add the path missing from a standalone SDK denial.
                    if ($sample[1] !== 'authorization.denied' || $prior[3] || ! $sample[3]) {
                        return null;
                    }
                    unset($history[$i]);
                    break;
                }
            }
            $history[] = $sample;
            usort($history, static fn ($a, $b) => $a[0] <=> $b[0]);
            $history = array_slice($history, -64);

            return $evaluate(array_filter($history, static fn ($row) => $row[0] <= $sample[0]));
        });
    }

    /** Compare the same UTC hour across active days. An anomalous count alone never opens an issue. */
    public function baseline(string $scope, int $count): ?array
    {
        $hour = intdiv(now()->timestamp, 3600);
        $key = 'sec3:baseline:'.hash('sha256', $scope).':'.($hour % 24);

        return $this->windows->change($key, 31 * 86400, function (array &$samples) use ($hour, $count) {
            $samples = array_filter($samples, fn ($h) => $h >= $hour - 720 && $h <= $hour, ARRAY_FILTER_USE_KEY);
            $samples[$hour] = ($samples[$hour] ?? 0) + $count;
            $current = $samples[$hour];
            $prior = $samples;
            unset($prior[$hour]);
            if (count($prior) < 7) {
                return null;
            }
            $median = collect($prior)->median();
            $mad = collect($prior)->map(fn ($v) => abs($v - $median))->median();
            $week = array_filter($prior, fn ($h) => $h >= $hour - 168, ARRAY_FILTER_USE_KEY);
            $ewma = reset($prior);
            foreach ($prior as $value) {
                $ewma = .25 * $value + .75 * $ewma;
            }
            $recent = $week ? collect($week)->median() : null;

            return ['hour_count' => $current, 'days' => count($prior), 'median_7d' => $recent, 'median_30d' => $median, 'mad' => $mad,
                'ewma' => round($ewma, 1), 'unusual' => $current > max(20, $median + 6 * max(1, $mad), 3 * $ewma, 3 * $recent)];
        });
    }
}
