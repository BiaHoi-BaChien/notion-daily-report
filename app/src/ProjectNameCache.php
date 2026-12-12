<?php

declare(strict_types=1);

namespace App;

/** Only project IDs, successful title lookups and expiration times may be persisted. */
final class ProjectNameCache
{
    private const TTL = 7 * 86400;
    private const MAX_FILE_BYTES = 1048576;
    private array $entries = [];
    private bool $dirty = false;

    public function __construct(private readonly ?string $path)
    {
        if ($path === null || !is_file($path)) {
            return;
        }
        $json = @file_get_contents($path, false, null, 0, self::MAX_FILE_BYTES + 1);
        if ($json === false || strlen($json) > self::MAX_FILE_BYTES) {
            return;
        }
        $entries = json_decode($json, true, 4);
        if (!is_array($entries)) {
            return;
        }
        $now = time();
        foreach ($entries as $id => $entry) {
            if (is_string($entry['name'] ?? null) && trim($entry['name']) !== ''
                && is_int($entry['expires'] ?? null) && $entry['expires'] > $now && $entry['expires'] <= $now + self::TTL
            ) {
                $this->entries[$id] = ['name' => $entry['name'], 'expires' => $entry['expires']];
            }
        }
    }

    public function get(string $id): ?string
    {
        return $this->entries[$id]['name'] ?? null;
    }

    public function put(string $id, string $name): void
    {
        if (trim($name) !== '') {
            $this->entries[$id] = ['name' => $name, 'expires' => time() + self::TTL];
            $this->dirty = true;
        }
    }

    public function save(): bool
    {
        if ($this->path === null || !$this->dirty) {
            return true;
        }
        $json = json_encode($this->entries, JSON_UNESCAPED_UNICODE);
        $dir = dirname($this->path);
        if ($json === false || strlen($json) > self::MAX_FILE_BYTES || !is_dir($dir) || !is_writable($dir)) {
            return false;
        }
        // tempnam creates a private file. Readers only see complete snapshots.
        $tmp = @tempnam($dir, '.projects-');
        if ($tmp === false) {
            return false;
        }
        if (@file_put_contents($tmp, $json) !== strlen($json) || !@rename($tmp, $this->path)) {
            @unlink($tmp);
            return false;
        }
        $this->dirty = false;
        return true;
    }
}
