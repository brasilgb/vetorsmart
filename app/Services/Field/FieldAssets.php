<?php

namespace App\Services\Field;

/**
 * Built files of the field app, read from the Vite manifest, so the phone can keep exactly what the app needs to open
 * without a connection.
 */
class FieldAssets
{
    public const string APP = 'resources/js/field/main.tsx';

    public const string WORKER = 'resources/js/field/worker.ts';

    private const string STYLES = 'resources/css/app.css';

    /**
     * @var array<string, array{file: string, css?: list<string>, assets?: list<string>, imports?: list<string>, dynamicImports?: list<string>}>|null
     */
    private ?array $manifest = null;

    public function available(): bool
    {
        return ! is_file(public_path('hot')) && isset($this->manifest()[self::APP], $this->manifest()[self::WORKER]);
    }

    public function worker(): string
    {
        return '/build/'.$this->manifest()[self::WORKER]['file'];
    }

    /**
     * @return list<string>
     */
    public function files(): array
    {
        $files = [];
        $seen = [];
        $queue = [self::APP, self::STYLES];

        while (($key = array_shift($queue)) !== null) {
            $chunk = $this->manifest()[$key] ?? null;

            if ($chunk === null || isset($seen[$key])) {
                continue;
            }

            $seen[$key] = true;
            array_push($files, $chunk['file'], ...($chunk['css'] ?? []));
            array_push($queue, ...($chunk['imports'] ?? []), ...($chunk['dynamicImports'] ?? []));
        }

        return array_values(array_map(fn (string $file): string => '/build/'.$file, array_unique($files)));
    }

    /**
     * Changes when any kept file changes: the names carry the hash of the content.
     */
    public function version(): string
    {
        return substr(hash('sha256', $this->worker().implode('|', $this->files())), 0, 12);
    }

    /**
     * @return array<string, array{file: string, css?: list<string>, assets?: list<string>, imports?: list<string>, dynamicImports?: list<string>}>
     */
    private function manifest(): array
    {
        if ($this->manifest === null) {
            $path = public_path('build/manifest.json');
            $decoded = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;
            $this->manifest = is_array($decoded) ? $decoded : [];
        }

        return $this->manifest;
    }
}
