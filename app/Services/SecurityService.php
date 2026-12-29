<?php

namespace App\Services;

use App\Models\Project;
use App\Models\Record;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class SecurityService
{
    protected array $threatPatterns = [
        'sqli' => [
            'patterns' => [
                "~['\"]\s*OR\s*['\"]?1['\"]?\s*=\s*['\"]?1\b~i",
                '~\bUNION\s+(?:ALL\s+)?SELECT\s+(?:\d|\*|NULL\b|[\w.]+\s*[,()]|[\w.]+\s+FROM\b)~i',
                '~(?:^|;)\s*DROP\s+TABLE\s+[\w\x60"]+~i',
                '~\bSLEEP\s*\(\s*\d+~i',
                '~\bFROM\s+INFORMATION_SCHEMA\.~i',
            ],
            'score' => 40,
        ],
        'xss' => [
            'patterns' => [
                '~<script(?:\s[^>]*|)>~i',
                '~^\s*javascript:\s*\S~i',
                '~<[^>]+\s(?:onerror|onload)\s*=\s*\S~i',
                '~<iframe\s+[^>]*src\s*=~i',
            ],
            'score' => 30,
        ],
        'path_traversal' => [
            'patterns' => [
                "/\.\.\//",
                "/\/etc\/passwd/",
                '~(?:^|/)\.env(?:$|[./])~i',
                "/config\/database\.php/",
                '~(?:^|/)\.git/~i',
                "/\.htaccess/",
                "/proc\/self/i",
            ],
            'score' => 50,
        ],
        'command_injection' => [
            'patterns' => [
                "/;\s*cat\s+/i",
                "/\|\s*grep\s+/i",
                "/&&\s*ls/i",
                "/curl\s+.*\|\s*sh/i",
            ],
            'score' => 60,
        ],
        'lfi_rfi' => [
            'patterns' => [
                "/php:\/\/filter/i",
                "/expect:\/\//i",
            ],
            'score' => 50,
        ],
    ];

    /**
     * Analyze a record for potential security threats.
     */
    public function analyze(Project $project, Record $record): void
    {
        if ($record->type !== 'request') {
            return;
        }

        $finding = $this->inspectRequest($project, $record->payload);
        if ($finding !== null) {
            $this->applyFinding($project, $record, $finding);
        }
    }

    /** @return array{threats: array, score: int}|null */
    public function inspectRequest(Project $project, array $payload): ?array
    {
        return $this->evaluate($project, $payload, [], false, app(SecurityBehavior::class));
    }

    /** Only rule metadata crosses the Cloud privacy boundary. No matched values. */
    public function signals(array $payload): array
    {
        $findings = [];
        $url = is_string($payload['url'] ?? null) ? $payload['url'] : '';
        // The authority and scheme belong to the observed request, not to its inputs.
        $target = preg_replace('~^https?://[^/?#]*~i', '', $url);
        [$path, $query] = array_pad(explode('?', $target, 2), 2, '');
        $this->scan('url', $path, $findings);
        foreach (explode('&', $query) as $pair) {
            [$key, $value] = array_pad(explode('=', $pair, 2), 2, '');
            $this->scan('query', $value, $findings, urldecode($key));
            $this->scan('query', $key, $findings);
        }
        foreach (['query' => 'query', 'payload' => 'body', 'headers' => 'headers'] as $field => $source) {
            if (isset($payload[$field])) {
                $input = $payload[$field];
                if (is_string($input) && preg_match('/^\s*[\[{]/', $input)) {
                    $input = json_decode($input, true, 32) ?? $input;
                }
                $this->scan($source, $input, $findings);
            }
        }

        return $findings;
    }

    /** Evaluate after replay checks. Only the Cloud adapter creates projected fields. */
    public function prepare(Project $project, array &$records, bool $projected): array
    {
        if (DB::transactionLevel() === 0) {
            return DB::transaction(function () use ($project, &$records, $projected) {
                $copy = $records;
                $findings = $this->prepare($project, $copy, $projected);
                $records = $copy;

                return $findings;
            }, 3);
        }
        $windows = new SecurityWindows(true);
        $keys = $traces = $result = $counts = $baselines = [];
        $now = now()->timestamp;
        foreach ($records as $index => &$row) {
            $type = $row['t'] ?? null;
            if (! $projected) {
                foreach ($row as $name => $_) {
                    if (is_string($name) && str_starts_with($name, '_security_')) {
                        unset($row[$name]);
                    }
                }
                if ($type === 'security-event') {
                    $row = SecuritySignals::event($row);
                }
            }
            if (! in_array($type, ['request', 'security-event', 'exception'], true)) {
                continue;
            }
            $trace = $this->traceKey($row);
            if ($trace && $type === 'request') {
                $traces[$trace]['request'] = array_intersect_key($row, array_flip(['deploy', 'route_path', 'method', 'status_code', '_security_path', 'url']));
            } elseif ($trace && $type === 'exception') {
                $traces[$trace]['exception'] = true;
            }
            $event = $type === 'security-event' ? $row['security_event'] : self::httpEvent((int) ($row['status_code'] ?? 0));
            if ($event === '') {
                continue;
            }
            $time = self::occurred($row, $now);
            if ($time <= $now - 300) {
                continue;
            }
            $actor = $projected ? ($row['_security_actor'] ?? null) : $this->address($row);
            $scope = $this->scope($project, $row);
            foreach (SecurityBehavior::keys($scope, $actor, $type === 'security-event' ? ($row['subject_key'] ?? null) : null, $event) as $window) {
                $keys[$window] = true;
            }
            if ($type === 'security-event' && intdiv($time, 3600) === intdiv($now, 3600) && in_array($row['security_event'] ?? '', ['auth.login_failed', 'auth.mfa_failed', 'authorization.denied', 'api.rate_limited'], true)) {
                $key = $this->scope($project, $row).'|'.$row['security_event'];
                $counts[$key] = ($counts[$key] ?? 0) + 1;
            }
        }
        unset($row);
        $windows->reserve(array_keys($keys));
        $behavior = new SecurityBehavior($windows);
        ksort($counts);
        foreach ($counts as $key => $count) {
            $baselines[$key] = $behavior->baseline($key, $count);
        }
        foreach ($records as $index => &$row) {
            $type = $row['t'] ?? null;
            if (! in_array($type, ['request', 'security-event'], true)) {
                continue;
            }
            $context = $traces[$this->traceKey($row)] ?? [];
            if ($type === 'security-event') {
                foreach (['route_path', 'method', 'deploy'] as $field) {
                    if (isset($context['request'][$field])) {
                        $row[$field] ??= $context['request'][$field];
                    }
                }
                $context['baseline'] = $baselines[$this->scope($project, $row).'|'.$row['security_event']] ?? null;
            }
            $finding = $this->evaluate($project, $row, $context, $projected, $behavior);
            unset($row['_security_actor'],$row['_security_signals'],$row['_security_path']);
            if ($finding) {
                $result[$index] = $finding;
            }
        }
        unset($row);

        $windows->flush();

        return $result;
    }

    private static function occurred(array $row, int $now): int
    {
        if (! isset($row['timestamp'])) {
            return $now;
        }
        $time = $row['timestamp'];

        return is_numeric($time) && $time > 0 && $time <= $now + 30 ? min((int) $time, $now) : 0;
    }

    private static function httpEvent(int $status): string
    {
        return match ($status) {
            404 => 'missing', 403 => 'authorization.denied', 429 => 'api.rate_limited', default => '',
        };
    }

    private function traceKey(array $row): ?string
    {
        $id = $row['trace_id'] ?? null;
        if (! is_string($id) || ! preg_match('/\A[a-f0-9]{32}\z/i', $id) || trim($id, '0') === '') {
            return null;
        }

        return strtolower($id).'|'.serialize([$row['environment'] ?? null, $row['service_name'] ?? null]);
    }

    private function scope(Project $project, array $row): string
    {
        return $project->id.'|'.hash('sha256', serialize([$row['environment'] ?? null, $row['service_name'] ?? null]));
    }

    public static function path(array $row): ?string
    {
        $url = $row['url'] ?? $row['route_path'] ?? null;
        if (! is_string($url)) {
            return null;
        }
        $path = parse_url($url, PHP_URL_PATH);

        return is_string($path) && $path !== '' ? rtrim(rawurldecode($path), '/') : null;
    }

    private function evaluate(Project $project, array $row, array $context, bool $projected, SecurityBehavior $behavior): ?array
    {
        $sdk = ($row['t'] ?? 'request') === 'security-event';
        $status = (int) (($sdk ? $context['request']['status_code'] ?? 0 : $row['status_code'] ?? 0));
        $http = self::httpEvent($status);
        $event = $sdk ? $row['security_event'] : $http;
        $signals = $sdk ? [] : ($projected ? ($row['_security_signals'] ?? []) : $this->signals($row));
        if (! $event && ! $signals) {
            return null;
        }
        if (count($signals) === 1 && isset($signals['scanner_agent']) && ! $event) {
            return null;
        }
        $actor = $projected ? ($row['_security_actor'] ?? null) : $this->address($row);
        $scope = $this->scope($project, $row);
        $settings = SecurityPolicy::settings($project);
        $disabled = $settings['disabled_rules'];
        $mode = $settings['sensitivity'];
        $path = $projected ? ($row['_security_path'] ?? null) : self::path($row);
        $path = $path ? hash('sha256', $scope.'|'.$path) : null;
        $subject = $sdk ? ($row['subject_key'] ?? null) : null;
        $reasons = [];
        $scan = isset($signals['scanner_agent']);
        unset($signals['scanner_agent']);
        $signals = array_diff_key($signals, array_flip($disabled));
        // A framework outcome and its HTTP status in the same trace count only once.
        $duplicate = $sdk && isset($context['request']) && $event === $http;
        $sequence = $duplicate ? null : match ($event) {
            'upload.suspicious' => ['upload', 75, 'The application explicitly reported a suspicious upload.'],
            'response.sensitive_data' => ['exposure', 100, 'The application explicitly reported a sensitive response.'],
            '' => null,
            default => $behavior->evaluate($scope, $actor, $subject, $event, $path, $scan || ! empty($signals), $mode, self::occurred($row, now()->timestamp), $this->traceKey($row)),
        };
        if ($sequence && ! in_array($sequence[0], $disabled, true)) {
            [$name,$points,$reason] = $sequence;
            $signals[$name] = ['type' => $name, 'source' => $sdk ? 'application' : 'behavior', 'score' => $points];
            $reasons[] = $reason;
        }
        if (! $signals) {
            return null;
        }
        uasort($signals, fn ($a, $b) => $b['score'] <=> $a['score'] ?: strcmp($a['type'], $b['type']));
        $primary = reset($signals);
        if (! $sdk) {
            $reasons[] = SecurityPolicy::RULES[$primary['type']].' in '.$primary['source'].'.';
            if ($scan) {
                $reasons[] = 'A scanner signature was also observed.';
            }
        }
        $score = min(100, array_sum(array_column($signals, 'score')) + ($scan && ! isset($signals['scanner']) ? 10 : 0));
        if ($mode === 'conservative' && $score < 50) {
            return null;
        }
        if (! in_array($primary['type'], ['privilege_change', 'exposure'], true)) {
            $score = min(95, $score);
        }
        if (isset($context['exception'])) {
            $reasons[] = 'The same trace also contains an exception.';
        }
        if ($context['baseline']['unusual'] ?? false) {
            $stats = $context['baseline'];
            $reasons[] = sprintf('Unusual volume for this UTC hour. %d events so far, compared with a median of %g across %d active days.', $stats['hour_count'], $stats['median_30d'], $stats['days']);
        }

        return ['scan_traces' => $primary['type'] === 'scanner' ? ($sequence[3] ?? []) : [],
            'threats' => array_values($signals), 'score' => $score, 'actor' => $actor,
            'subject' => $subject, 'reasons' => $reasons, 'baseline' => $context['baseline'] ?? null,
            'confidence' => $sequence || count($signals) > 1 || $scan ? 'high' : 'medium'];
    }

    private function scan(string $source, mixed $input, array &$found, string $key = '', int $depth = 0): void
    {
        if (is_array($input)) {
            if ($depth < 32) {
                foreach ($input as $name => $part) {
                    $field = is_string($name) ? strtolower($name) : $key;
                    if (is_string($name) && $source !== 'headers') {
                        $this->scan($source, $name, $found);
                    }
                    $this->scan($source, $part, $found, $field, $depth + 1);
                }
            }

            return;
        }
        if (! is_string($input) || $input === '') {
            return;
        }
        if (in_array(strtolower($key), ['password', 'password_confirmation', 'secret', 'token', 'access_token', 'authorization', 'cookie'], true)) {
            return;
        }
        $text = rawurldecode($source === 'query' ? str_replace('+', ' ', $input) : $input);
        if ($source === 'headers' && strtolower($key) === 'user-agent' &&
            preg_match('~\b(sqlmap|nmap|nikto|dirbuster|gobuster)\b~i', $text)) {
            $found['scanner_agent'] = ['type' => 'scanner_agent', 'source' => $source, 'score' => 40];
        }
        if ($source === 'headers' && in_array(strtolower($key), ['referer', 'accept', 'authorization', 'cookie', 'user-agent', 'origin'], true)) {
            return;
        }
        $field = strtolower($key);
        $content = in_array($source, ['query', 'body'], true) && preg_match('/(?:^|[\[_])(body|content|code|comment|description|message|markdown|editor|html|text|search|q|query|example|snippet|documentation|article|post|bio)\]*$/i', $field);
        if ($content && ! preg_match('~(?:\.\./){2,}|(?:php|expect)://|(?:\bunion\s+(?:all\s+)?select\b)|(?:\bor\s+1\s*=\s*1\b)~i', $text)) {
            return;
        }
        $values = [$text];
        // Decode complete tokens only. Encoding alone contributes no points.
        if (strlen($text) >= 8 && strlen($text) <= 65536 && preg_match('~^[a-zA-Z0-9+/]+=*$~D', $text)) {
            $decoded = ctype_xdigit($text) && strlen($text) % 2 === 0 ? hex2bin($text) : base64_decode($text, true);
            if ($decoded !== false && ctype_print($decoded)) {
                $values[] = $decoded;
            }
        }
        foreach ($values as $value) {
            foreach ($this->threatPatterns as $type => $config) {
                if (isset($found[$type])) {
                    continue;
                }
                $patterns = $config['patterns'];
                if ($type === 'lfi_rfi' && ($source === 'url' ||
                    (in_array($source, ['query', 'body'], true) &&
                    preg_match('~(?:^|[_\[])(?:file|filename|path|page|include|require|template|view|document|module|resource|src|load)\]*$~i', $key)))) {
                    $patterns[] = '~https?://[^\s/?#]+/[^\s?#]*\.(?:txt|php\d*|exe)(?:$|[?#])~i';
                }
                foreach ($patterns as $pattern) {
                    if (preg_match($pattern, $value)) {
                        $found[$type] = ['type' => $type, 'source' => $source, 'score' => $config['score']];
                        if (in_array($field, ['file', 'filename', 'path', 'page', 'include', 'require', 'template', 'view', 'document', 'module', 'resource', 'src', 'load', 'id', 'name', 'url', 'redirect', 'sort', 'category', 'filter'], true)) {
                            $found[$type]['field'] = $field;
                        }
                        break;
                    }
                }
            }
        }
    }

    public function address(array $payload): ?string
    {
        $ip = $payload['ip'] ?? null;
        if (! is_string($ip) || ! filter_var($ip, FILTER_VALIDATE_IP)) {
            return null;
        }

        $canonical = inet_ntop(inet_pton($ip));

        return in_array($canonical, ['0.0.0.0', '::'], true) ? null : $canonical;
    }

    // Only the newest $limit points can affect a capped sliding sum.
    private function window(Project $project, string $ip, string $kind, int $seconds, int $points, int $limit): int
    {
        $key = 'sec2:'.$project->id.':'.$kind.':'.hash('sha256', $ip);

        return (new SecurityWindows)->change($key, $seconds, function (array &$entries) use ($seconds, $points, $limit) {
            $now = now()->timestamp;
            $entries = array_filter($entries, fn ($time) => $time > $now - $seconds);
            $entries = array_slice(array_merge($entries, array_fill(0, $points, $now)), -$limit);

            return count($entries);
        });
    }

    public function applyFinding(Project $project, Record $record, array $finding): void
    {
        $payload = $record->payload;
        $actor = $finding['actor'] ?? null;
        $score = $finding['score'];
        $settings = SecurityPolicy::settings($project);
        $risk = match (true) {
            $score >= 100 => 'critical',$score >= 70 => 'high',$score >= 30 => 'medium',default => 'low'
        };
        $primary = $finding['threats'][0];
        $rule = $primary['type'];
        $scope = $this->scope($project, $payload);
        $route = is_string($payload['route_path'] ?? null) && $payload['route_path'] !== '' ? hash('sha256', serialize([$scope, $payload['method'] ?? null, $payload['route_path']])) : null;
        $context = ['rule' => $rule, 'route' => $route, 'field' => $primary['field'] ?? null,
            'transient' => in_array($rule, ['scanner', 'access_burst', 'login_burst', 'multi_account', 'mfa'], true)];
        $identity = in_array($rule, ['login_burst', 'sign_in', 'mfa', 'privilege_change'], true) ? $finding['subject'] ?? $actor : $actor;
        $hash = md5(serialize(['security-v3', $scope, $identity, $context, $score === 100]));
        $suppressed = SecurityPolicy::suppressed($project, $hash, $context);
        $shadow = $settings['sensitivity'] === 'shadow';
        $reputation = $actor && ! $suppressed && ! $shadow ? $this->window($project, $scope.$actor, 'risk', 86400, $score, 100) : null;
        $impact = match ($rule) {
            'exposure' => 'The application reported a disclosure. Confirm the affected data and recipients.',
            'privilege_change' => 'An account permission changed. Verify that the change was authorized.',
            'sign_in' => 'Authentication succeeded. Account ownership needs review.',
            'environment','configuration','file_integrity','suspicious_files' => 'A configuration or release change needs review.',
            default => 'No successful compromise established.',
        };
        $action = match ($rule) {
            'sign_in','privilege_change','login_burst','mfa','multi_account' => 'Review account activity, MFA outcomes and active sessions.',
            'scanner','access_burst' => 'Check route coverage and rate limiting before restricting traffic.',
            'exposure','upload' => 'Inspect the application policy and access logs without sharing sensitive content.',
            'environment','configuration','file_integrity','suspicious_files' => 'Check production settings and compare the deployed files with the approved build.',
            default => 'Review the matching field and trace. Verify validation and authorization on this route.',
        };
        if (! empty($finding['scan_traces'])) {
            $payload['_security_scan_traces'] = $finding['scan_traces'];
        }
        $payload['_security_threats'] = $finding['threats'];
        $payload['_security_score'] = $score;
        $payload['_security_risk'] = $risk;
        $payload['_security_reputation'] = $reputation;
        $payload['_security_confidence'] = $finding['confidence'];
        $payload['_security_impact'] = $impact;
        $payload['_security_reasons'] = $finding['reasons'];
        $payload['_security_recommendation'] = $action;
        if ($finding['baseline'] ?? null) {
            $payload['_security_baseline'] = $finding['baseline'];
        }
        $payload['_security_mode'] = $suppressed ? 'suppressed' : ($shadow ? 'shadow' : 'active');
        $record->update(['payload' => $payload]);
        if ($shadow || $suppressed) {
            SecurityPolicy::observe($project);

            return;
        }
        $issue = app(IssueImpact::class)->record($project, $record, $hash, null, 'security', SecurityPolicy::RULES[$rule], implode(' ', $finding['reasons']).' '.$impact);
        if ($issue->security_context != $context) {
            $issue->security_context = $context;
            $issue->save();
        }
        if ($settings['notifications'] && $issue->status === 'open') {
            app(AlertService::class)->notifySecurity($issue);
        }
    }

    public function audit(Project $project, Record $record): void
    {
        $data = $record->payload;
        $flags = $data['_security_audit'] ?? SecuritySignals::audit(is_array($data['payload'] ?? null) ? $data['payload'] : []);
        $findings = [];
        if ($flags['production'] && $flags['debug']) {
            $findings['environment'] = 80;
        }
        if ($flags['public_files']) {
            $findings['suspicious_files'] = 75;
        }
        if ($flags['production'] && ($flags['insecure_cookie'] || $flags['listing'])) {
            $findings['configuration'] = 40;
        }
        $release = $data['commit_sha'] ?? $data['deploy'] ?? null;
        if (isset($flags['integrity']) && is_string($release) && $release !== '') {
            $key = 'security:files:'.hash('sha256', $this->scope($project, $data).'|'.$release);
            Cache::add($key, $flags['integrity'], 30 * 86400);
            if (Cache::get($key, $flags['integrity']) !== $flags['integrity']) {
                $findings['file_integrity'] = 70;
            }
        }
        $findings = array_diff_key($findings, array_flip(SecurityPolicy::settings($project)['disabled_rules']));
        if (! $findings) {
            return;
        }
        arsort($findings);
        $threats = $reasons = [];
        foreach ($findings as $rule => $score) {
            $threats[] = ['type' => $rule, 'source' => 'audit', 'score' => $score];
            $reasons[] = SecurityPolicy::RULES[$rule].'.';
        }
        $this->applyFinding($project, $record, ['score' => max($findings), 'threats' => $threats, 'confidence' => 'high', 'reasons' => $reasons]);
    }
}
