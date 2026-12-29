<?php

namespace App\Services\Dependencies;

use DateTimeImmutable;
use DOMDocument;
use DOMXPath;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Symfony\Component\Yaml\Yaml;
use UnexpectedValueException;

/** Only fixed public endpoints. No customer inputs are used to build requests. */
final class ReleaseSources
{
    public const OFFICIAL = [
        'php' => 'https://www.php.net/supported-versions.php',
        'laravel' => 'https://laravel.com/docs/releases',
        'go' => 'https://go.dev/dl/?mode=json',
        'rust' => 'https://static.rust-lang.org/dist/channel-rust-stable.toml',
    ];

    // Scoped to one command run. Do not spend a timeout per product on a down host.
    private bool $repository = false;

    public function usingRepository(): bool
    {
        return $this->repository;
    }

    public function fetch(string $product, string $provider): array
    {
        if (! isset(self::OFFICIAL[$product]) || ! in_array($provider, ['official', 'endoflife.date'], true)) {
            throw new UnexpectedValueException('Unknown lifecycle source');
        }
        if ($provider === 'official') {
            $response = self::download(self::OFFICIAL[$product]);
            $lines = match ($product) {
                'php', 'laravel' => self::table($product, $response->body()),
                'go' => self::go($response->json()),
                'rust' => self::rust($response->body()),
            };
        } else {
            $lines = $this->releaseHistory($product);
        }
        if (! $lines) {
            throw new UnexpectedValueException('Empty release response');
        }
        ksort($lines, SORT_NATURAL);

        return $lines;
    }

    private static function download(string $url, bool $hasFallback = false): Response
    {
        $request = Http::connectTimeout($hasFallback ? 4 : 10)->timeout(20)
            ->withOptions(['allow_redirects' => ['max' => 3, 'protocols' => ['https']]]);
        if (! $hasFallback) {
            $request->retry(2, 500, static fn ($error) => $error instanceof ConnectionException, throw: false);
        }
        $response = $request->get($url)->throw();
        if ($response->status() !== 200 || strlen($response->body()) > 4000000) {
            throw new UnexpectedValueException('Invalid release response');
        }

        return $response;
    }

    private function releaseHistory(string $product): array
    {
        if (! $this->repository) {
            try {
                $response = self::download('https://endoflife.date/api/v1/products/'.$product, true);

                return self::catalog($product, $response->json());
            } catch (ConnectionException|RequestException $error) {
                if ($error instanceof RequestException && ! $error->response->serverError()
                    && ! in_array($error->response->status(), [408, 429], true)) {
                    throw $error;
                }
                $this->repository = true;
            }
        }

        // The project's own source files, not a third-party copy of the API.
        $response = self::download('https://raw.githubusercontent.com/endoflife-date/endoflife.date/master/products/'.$product.'.md');

        return self::repositoryCatalog($product, $response);
    }

    private static function repositoryCatalog(string $product, Response $response): array
    {
        $parts = preg_split('/^---\r?$/m', $response->body(), 3);
        if (count($parts) !== 3 || $parts[0] !== '' || strlen($parts[1]) > 256000) {
            throw new UnexpectedValueException('Missing product metadata');
        }
        // Keep date scalars as strings so YAML cannot normalize invalid dates.
        $yaml = preg_replace('/^(\s*(?:releaseDate|eoas|eol):\s*)(\d{4}-\d{2}-\d{2})(?=\s|$)/m', '$1"$2"', $parts[1]);
        $data = Yaml::parse($yaml, Yaml::PARSE_EXCEPTION_ON_ALIAS | Yaml::PARSE_EXCEPTION_ON_INVALID_TYPE);
        if (($data['permalink'] ?? null) !== '/'.$product || ! is_array($data['releases'] ?? null)) {
            throw new UnexpectedValueException('Unrelated product metadata');
        }
        $today = now('UTC')->toDateString();
        $rows = [];
        foreach ($data['releases'] as $release) {
            $eol = $release['eol'] ?? null;
            if (! is_string($eol) && $eol !== false) {
                throw new UnexpectedValueException('Missing support information');
            }
            $expired = $eol !== false && $eol < $today;
            $rows[] = [
                'name' => $release['releaseCycle'] ?? null,
                'releaseDate' => self::date($release['releaseDate'] ?? null),
                'latest' => ['name' => $release['latest'] ?? null],
                'eoasFrom' => $release['eoas'] ?? null,
                'eolFrom' => $eol === false ? null : $eol,
                'isEol' => $expired,
                'isMaintained' => ! $expired,
            ];
        }

        return self::catalog($product, [
            'generated_at' => $response->header('Date'),
            'result' => ['name' => $product, 'releases' => $rows],
        ]);
    }

    private static function date(mixed $value, string $format = 'Y-m-d'): string
    {
        $date = is_string($value) ? DateTimeImmutable::createFromFormat('!'.$format, $value) : false;
        if (! $date || $date->format($format) !== $value) {
            throw new UnexpectedValueException('Invalid release date');
        }

        return $date->format('Y-m-d');
    }

    private static function catalog(string $product, array $data): array
    {
        $result = $data['result'] ?? [];
        $generated = strtotime($data['generated_at'] ?? '');
        if (($result['name'] ?? null) !== $product || ! is_array($result['releases'] ?? null)
            || ! $generated || $generated < now()->subDays(7)->timestamp || $generated > now()->addDay()->timestamp) {
            throw new UnexpectedValueException('Missing, outdated or unrelated release data');
        }
        $lines = [];
        foreach ($result['releases'] as $release) {
            $line = $release['name'] ?? '';
            if (! is_string($line) || ! preg_match('/^\d+(?:\.\d+)?$/D', $line) || isset($lines[$line])
                || ! is_bool($release['isEol'] ?? null) || ! array_key_exists('eolFrom', $release)) {
                throw new UnexpectedValueException('Invalid release series');
            }
            $latest = $release['latest']['name'] ?? null;
            if ($latest !== null && (! is_string($latest) || ! str_starts_with($latest, $line.'.') || ! preg_match('/^\d+\.\d+(?:\.\d+)?$/D', $latest))) {
                throw new UnexpectedValueException('Invalid latest release');
            }
            $until = isset($release['eolFrom']) ? self::date($release['eolFrom']) : null;
            $active = isset($release['eoasFrom']) ? self::date($release['eoasFrom']) : null;
            if ($until && (($active && $active > $until) || $until < self::date($release['releaseDate'] ?? null))) {
                throw new UnexpectedValueException('Inconsistent support dates');
            }
            $lines[$line] = compact('active', 'until', 'latest') + ['maintained' => ($release['isMaintained'] ?? null) === true && ! $release['isEol']];
        }

        return $lines;
    }

    private static function table(string $product, string $html): array
    {
        $php = $product === 'php';
        $heading = $php ? 'Security Support Until' : 'Security Fixes Until';
        $doc = new DOMDocument;
        $doc->loadHTML($html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new DOMXPath($doc);
        $lines = [];
        foreach ($xpath->query("//table[.//th[normalize-space(.)='$heading']]//tr[td]") as $row) {
            $cells = [];
            foreach ($xpath->query('./td', $row) as $cell) {
                $cells[] = trim(preg_replace('/\s+/u', ' ', $cell->textContent));
            }
            $line = $cells[0] ?? '';
            if (! preg_match('/^\d+(?:\.\d+)?$/D', $line) || isset($lines[$line])) {
                throw new UnexpectedValueException('Unrecognized support table');
            }
            $format = $php ? 'j M Y' : 'F jS, Y';
            $end = $cells[3] ?? '';
            // A quarter is not a precise deadline.
            $active = preg_match('/^Q[1-4] \d{4}$/D', $end) ? null : self::date($end, $format);
            $until = self::date($cells[$php ? 5 : 4] ?? null, $format);
            if ($active && $active > $until) {
                throw new UnexpectedValueException('Invalid support interval');
            }
            $lines[$line] = compact('active', 'until');
        }

        return $lines;
    }

    private static function go(array $releases): array
    {
        $lines = [];
        foreach ($releases as $release) {
            if (($release['stable'] ?? false) !== true) {
                continue;
            }
            if (! preg_match('/^go((\d+\.\d+)(?:\.\d+)?)$/D', $release['version'] ?? '', $m)) {
                throw new UnexpectedValueException('Invalid Go release');
            }
            $lines[$m[2]] = ['latest' => $m[1], 'maintained' => true, 'until' => null];
        }
        if (count($lines) < 2) {
            throw new UnexpectedValueException('Incomplete Go release list');
        }

        return $lines;
    }

    private static function rust(string $manifest): array
    {
        if (! preg_match('/^\[pkg\.rust\]\s+version\s*=\s*"((\d+\.\d+)\.\d+)(?: |")/m', $manifest, $m)) {
            throw new UnexpectedValueException('Invalid Rust stable manifest');
        }

        return [$m[2] => ['latest' => $m[1], 'maintained' => true, 'until' => null]];
    }
}
