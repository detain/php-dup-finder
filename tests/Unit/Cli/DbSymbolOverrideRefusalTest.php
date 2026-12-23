<?php

declare(strict_types=1);

namespace Phpdup\Tests\Unit\Cli;

use Phpdup\Cli\ConfigLoader;
use PHPUnit\Framework\TestCase;

/**
 * sh-12 (php-dup-finder-shell-012): extractDbSymbols() REFUSES, it does
 * not silently drop. The overrides/profile/config-file tiers consumed by
 * extractDbSymbols() used to swallow typo'd db-symbol operations through
 * two bare `continue`s — feeding `db_symbols_methods => ['delet' => ...]`
 * lost the entry without a word while the config-FILE lane
 * (admitDbSymbols, via validate()) refused the same bytes loudly.
 *
 * One voice, two doors: every pin below byte-compares the programmatic
 * refusal against the file lane's EXISTING sentence (the shared
 * admitDbSymbols grammar), swapped only in the provenance tail — the
 * tier dialect extractDriftVocabulary() established for this same
 * three-tier method (' (from overrides)' / ' (from config file)' /
 * ' (from profile)'). The offending class is InvalidArgumentException
 * (fail-fast for programmatic callers); the CLI's shared catch arms in
 * Command render it as the conventional friendly exit 2, exactly like
 * the E-28 coercers' refusals.
 */
final class DbSymbolOverrideRefusalTest extends TestCase
{
    /** The five-op census as BOTH doors echo it (DbOpRegistry constant order). */
    private const OP_LIST = 'db.read|db.write|db.delete|db.execute|db.query';

    // ── the plan's acceptance, verbatim ─────────────────────────────────

    public function testTypoOpDictEntryThrowsNamingTheOffendingEntry(): void
    {
        // ['delet' => ...] — the acceptance shape: the name 'delet' must
        // appear in the refusal. (Its value is itself the dropped op tag
        // spelled as a symbol name would be: no entry of this shape may
        // vanish any more.)
        $loader = new ConfigLoader();
        try {
            $loader->load(paths: ['src'], configFile: null, overrides: [
                'db_symbols_methods' => ['delet' => 'delet'],
            ]);
            $this->fail('a typo\'d op must refuse the overrides lane, not be dropped');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('delet', $e->getMessage());
            $this->assertSame(
                "db_symbols.methods.delet must be one of " . self::OP_LIST . " (from overrides)",
                $e->getMessage(),
            );
        }
    }

    // ── leg 2 (the former op `continue`), both buckets, voice parity ────

    public function testOpLegRefusesWithTheFileLanesSentenceOnBothBuckets(): void
    {
        foreach (['methods', 'functions'] as $bucket) {
            $loader = new ConfigLoader();
            try {
                $loader->load(paths: ['src'], configFile: null, overrides: [
                    'db_symbols_' . $bucket => ['frob' => 'delet'],
                ]);
                $this->fail("a typo'd op must refuse the $bucket overrides lane");
            } catch (\InvalidArgumentException $e) {
                $overrideMessage = $e->getMessage();
            }

            // The SAME bytes on the file lane (admitDbSymbols via the
            // validated load route) — shared sentence, swapped tail.
            $fileMessage = $this->fileLaneRefusal(['db_symbols' => [$bucket => ['frob' => 'delet']]]);

            $this->assertSame(
                $this->stripTail($fileMessage),
                $this->stripTail($overrideMessage),
                "db_symbols.$bucket: the overrides door must re-speak the file door's sentence verbatim",
            );
            $this->assertSame(
                "db_symbols.$bucket.frob must be one of " . self::OP_LIST . " (from overrides)",
                $overrideMessage,
            );
        }
    }

    public function testNonStringOpRidesTheOpLegLikeTheFileLane(): void
    {
        // ['get' => ['db.read']] — the bracket-lost shape. The file lane
        // folds !is_string($op) into its "must be one of" arm; so must
        // the overrides lane (it used to land in the KEY-leg continue).
        $loader = new ConfigLoader();
        try {
            $loader->load(paths: ['src'], configFile: null, overrides: [
                'db_symbols_methods' => ['get' => ['db.read']],
            ]);
            $this->fail('a non-string op must refuse, not be dropped');
        } catch (\InvalidArgumentException $e) {
            $this->assertSame(
                "db_symbols.methods.get must be one of " . self::OP_LIST . " (from overrides)",
                $e->getMessage(),
            );
        }
    }

    // ── leg 1 (the former key `continue`) ───────────────────────────────

    public function testKeyLegRefusesEmptyAndIntKeysWithTheFileLanesSentence(): void
    {
        // Numeric string keys arrive as int keys through PHP's array
        // subscript cast; the empty string is the other file-lane shape.
        foreach (['int' => [7 => 'db.read'], 'empty' => ['' => 'db.read']] as $label => $pack) {
            $loader = new ConfigLoader();
            try {
                $loader->load(paths: ['src'], configFile: null, overrides: [
                    'db_symbols_functions' => $pack,
                ]);
                $this->fail("a $label key must refuse the overrides lane, not be dropped");
            } catch (\InvalidArgumentException $e) {
                $overrideMessage = $e->getMessage();
            }

            $this->assertSame(
                'db_symbols.functions keys must be non-empty strings (from overrides)',
                $overrideMessage,
                "key-leg refusal ($label) must re-speak the file-lane keys sentence",
            );
            // Parity with the file door's keys arm, tail swapped.
            $fileMessage = $this->fileLaneRefusal(['db_symbols' => ['functions' => $pack]]);
            $this->assertSame($this->stripTail($fileMessage), $this->stripTail($overrideMessage));
        }
    }

    // ── tier provenance: the tail names the tier that fed the offender ──

    public function testProfileTierRefusalNamesItsTier(): void
    {
        // admit() is the programmatic door (validate-config probe and the
        // live load share it, once-S53); a hand-built profile tier with a
        // typo'd op refuses through the '(from profile)' provenance.
        $loader = new ConfigLoader();
        try {
            $loader->admit(data: [], profileOverrides: ['db_symbols_methods' => ['frob' => 'delet']]);
            $this->fail('a typo\'d op must refuse the profile tier at extraction');
        } catch (\InvalidArgumentException $e) {
            $this->assertSame(
                "db_symbols.methods.frob must be one of " . self::OP_LIST . " (from profile)",
                $e->getMessage(),
            );
        }
    }

    public function testUnvalidatedFileTierRefusalNamesItsTier(): void
    {
        // With no $source, admit() runs no validate() pass, so the file
        // tier reaches extractDbSymbols UNscreened — exactly the silent
        // drop shell-012 names. It now refuses through '(from config
        // file)' while still answering with the file door's sentence.
        $loader = new ConfigLoader();
        try {
            $loader->admit(data: ['db_symbols' => ['methods' => ['frob' => 'delet']]]);
            $this->fail('an unscreened file-tier op must refuse at extraction');
        } catch (\InvalidArgumentException $e) {
            $this->assertSame(
                "db_symbols.methods.frob must be one of " . self::OP_LIST . " (from config file)",
                $e->getMessage(),
            );
        }
    }

    public function testDictTierOffenderRefusesEvenBesideAValidFilePack(): void
    {
        // Provenance honesty: the dict tier wins the pack, so its broken
        // entry is what refuses — the tail must say 'overrides', never
        // misattribute the offender to the file tier.
        $tmp = sys_get_temp_dir() . '/phpdup-sh12-' . uniqid() . '.json';
        file_put_contents($tmp, json_encode([
            'db_symbols' => ['methods' => ['fileget' => 'db.write']],
        ]));
        try {
            $loader = new ConfigLoader();
            $loader->load(paths: ['src'], configFile: $tmp, overrides: [
                'db_symbols_methods' => ['delet' => 'delet'],
            ]);
            $this->fail('the winning tier owns the refusal');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringEndsWith('(from overrides)', $e->getMessage());
        } finally {
            @unlink($tmp);
        }
    }

    // ── valid rows admit unchanged, on every tier ───────────────────────

    public function testValidRowsAdmitUnchangedAcrossTheTiers(): void
    {
        // Control pair for the whole file: the identical VALID bytes the
        // pre-sh-12 code admitted keep landing byte-identically — no
        // tier widened its door on the way to refusing.
        $loader = new ConfigLoader();
        $config = $loader->load(paths: ['src'], configFile: null, overrides: [
            'db_symbols_methods'   => ['MyFind' => 'db.read', 'deleter' => 'db.delete'],
            'db_symbols_functions' => ['my_func' => 'db.query'],
        ]);
        $this->assertSame(
            ['myfind' => 'db.read', 'deleter' => 'db.delete'],
            $config->dbSymbolsMethods,
        );
        $this->assertSame(['my_func' => 'db.query'], $config->dbSymbolsFunctions);

        $fromProfile = (new ConfigLoader())->admit(
            data: [],
            profileOverrides: ['db_symbols_functions' => ['profq' => 'db.execute']],
        );
        $this->assertSame(['profq' => 'db.execute'], $fromProfile->dbSymbolsFunctions);

        // The inert default stays inert: an empty tier mints no refusal.
        $plain = (new ConfigLoader())->load(paths: ['src'], configFile: null);
        $this->assertSame([], $plain->dbSymbolsMethods);
        $this->assertSame([], $plain->dbSymbolsFunctions);
    }

    // ── venue helpers ────────────────────────────────────────────────────

    /**
     * Drive the file door (admitDbSymbols through validate()) and return
     * its refusal sentence. Same bytes, programmatic-shape payload — the
     * file lane is the voice anchor this step adapts, never replaces.
     */
    private function fileLaneRefusal(array $payload): string
    {
        try {
            (new ConfigLoader())->validate($payload, '/tmp/sh12-parity-anchor.json');
        } catch (\RuntimeException $e) {
            return $e->getMessage();
        }
        $this->fail('the file door must refuse what the overrides door now refuses: '
            . json_encode($payload));
    }

    /** Drop the provenance tail so the two doors' SHARED sentence compares. */
    private function stripTail(string $message): string
    {
        foreach ([' in /tmp/sh12-parity-anchor.json', ' (from overrides)'] as $tail) {
            if (str_ends_with($message, $tail)) {
                return substr($message, 0, -strlen($tail));
            }
        }
        return $message;
    }
}
