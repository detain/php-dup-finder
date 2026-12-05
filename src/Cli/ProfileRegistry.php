<?php
declare(strict_types=1);

namespace Phpdup\Cli;

/**
 * Loads profile JSON from the bundled `profiles/` directory.
 *
 * Profiles ship as part of the package; consumers can also bundle
 * their own by passing a custom $rootDir. Each profile file looks
 * like a phpdup.json fragment and is folded into the user's
 * config as a low-priority override (explicit CLI flags + the
 * user's --config still win).
 */
final class ProfileRegistry
{
    public function __construct(
        private readonly string $rootDir,
    ) {
    }

    public static function bundled(): self
    {
        return new self(dirname(__DIR__, 2) . '/profiles');
    }

    /**
     * once-S54 (php-dup-finder-once-123 / once-169): the document path a
     * profile name resolves to — the single venue authority every
     * profile-admission message names, so a refusal or a drop warning can
     * point at the FILE, not just the name. load() reads this same path;
     * there is no second spelling.
     */
    public function pathFor(string $name): string
    {
        return $this->rootDir . DIRECTORY_SEPARATOR . $name . '.json';
    }

    /**
     * @return array<string, mixed>
     * @throws \RuntimeException when the profile JSON is missing or invalid
     */
    public function load(string $name): array
    {
        $file = $this->pathFor($name);
        if (!is_file($file)) {
            throw new \RuntimeException("Unknown profile '$name' (looked at $file)");
        }
        $data = json_decode((string)file_get_contents($file), true);
        if (!is_array($data)) {
            throw new \RuntimeException("Profile '$name' is not valid JSON: $file");
        }
        // Drop the human-readable description so it doesn't leak into
        // the validator (which rejects unknown keys). once-S54: this
        // metadata tier is DOCUMENTED, not lost — a profile document may
        // ship `_description` and it is silently shed here (and by the
        // shared admit() door for the file leg, once-S138), while a
        // per-directory .phpdup.json carrying the same key still refuses:
        // the strip follows the document CLASS, never the key name.
        // The asymmetry's docs home is the profile-admission box in
        // docs/CLI.md ("What a profile document may carry").
        unset($data['_description']);
        return $data;
    }

    /** @return list<string> */
    public function listAvailable(): array
    {
        if (!is_dir($this->rootDir)) {
            return [];
        }
        $out = [];
        foreach (scandir($this->rootDir) ?: [] as $entry) {
            if (str_ends_with($entry, '.json')) {
                $out[] = substr($entry, 0, -5);
            }
        }
        sort($out);
        return $out;
    }
}
