<?php
declare(strict_types=1);

namespace Phpdup\Cli;

use Phpdup\Util\Json;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * `phpdup init` — generate a starter phpdup.json for the current project.
 *
 * Auto-detects the framework via ProjectProfileDetector and bakes the
 * profile's exclude/kinds/min_block_size/min_cluster_impact into the
 * generated file. No `profile` key is written — settings are inline.
 * The detected profile prints in registry-canonical casing (once-099) and
 * the success leg ends with the `-c phpdup.json` binding hint (once-056):
 * a root config is never auto-discovered.
 */
final class InitCommand extends Command
{
    #[\Override]
    protected function configure(): void
    {
        $this->setName('init')
            ->setDescription('Scaffold a phpdup.json in the current directory.')
            ->setHelp(<<<'HELP'
Generate a <info>phpdup.json</info> tuned for the current project.

The command sniffs the working directory for known framework markers
(Laravel, Symfony, Drupal, WordPress, …) and produces a config with
appropriate <comment>exclude</comment> globs, <comment>kinds</comment>,
<comment>min_block_size</comment>, and <comment>min_cluster_impact</comment>.

Use <info>--profile=<name></info> to override auto-detection.
Use <info>--force</info> to overwrite an existing phpdup.json without prompting.
HELP
            )
            ->addOption(
                'profile',
                'p',
                InputOption::VALUE_REQUIRED,
                // once-S25 (php-dup-finder-once-048): the roster is RENDERED
                // from ProjectProfileDetector::KNOWN_PROFILES — the one source.
                // The hand-typed shorthand omitted myadmin (and collapsed 29
                // db-aware packs behind a wildcard), so `init --profile` help
                // lied about the names it would actually admit.
                'Manually specify a profile (' . implode('|', ProjectProfileDetector::knownProfiles()) . ')',
            )
            ->addOption(
                'force',
                'f',
                InputOption::VALUE_NONE,
                'Overwrite phpdup.json if it already exists (no interactive prompt)',
            );
    }

    #[\Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $cwd = getcwd();
        if ($cwd === false) {
            $output->writeln('<error>phpdup init: cannot determine current working directory</error>');
            return Command::FAILURE;
        }

        $configFile = $cwd . DIRECTORY_SEPARATOR . 'phpdup.json';

        if (is_file($configFile) && !$input->getOption('force')) {
            // once-S98 (php-dup-finder-once-123, QA-L5b): "nothing to do"
            // used to exit 1 with an <error> tag even though re-running
            // init over an already-present config writes nothing and
            // breaks nothing. Honest no-op: announce the nothing-written
            // state and exit 0 — scripts that run `phpdup init` before
            // every analysis no longer see a spurious failure. --force
            // keeps its overwrite contract; unknown-profile and write
            // failures still exit 1 (loud failure posture untouched).
            $output->writeln("<comment>phpdup init: phpdup.json already exists — nothing written (use --force to overwrite)</comment>");
            return Command::SUCCESS;
        }

        $profileOpt = $input->getOption('profile');
        if ($profileOpt !== null) {
            $profileName = (string)$profileOpt;
        } else {
            $detector = new ProjectProfileDetector();
            $profileName = $detector->detectIn($cwd) ?? 'generic';
            // shell-S09 (php-dup-finder-shell-038): untrusted path/marker bytes
            // get no closer to the terminal than an OutputFormatter::escape.
            // The AuditCommand discipline, applied to every output leg below:
            // escape AT the sink, so the values keep their raw bytes for the
            // logic that consumes them. Roster names pass through unchanged —
            // the wrap is the invariant, not a reaction to a known payload.
            //
            // once-099 (E-24): the name rides out in registry-canonical
            // casing — the same spelling analyze's --profile roster prints
            // and both admission doors compare with ===. The old strtoupper
            // made init the one venue minting a casing every command then
            // rejected, init's own :98 check included: copy-paste poison.
            $output->writeln("<info>phpdup</info> auto-detected profile: " . OutputFormatter::escape($profileName));
        }

        $registry = ProfileRegistry::bundled();
        if (!in_array($profileName, $registry->listAvailable(), true)) {
            $output->writeln(sprintf(
                '<error>phpdup init: unknown profile "%s" (available: %s)</error>',
                OutputFormatter::escape($profileName),
                OutputFormatter::escape(implode('|', $registry->listAvailable())),
            ));
            return Command::FAILURE;
        }

        $profileData = $registry->load($profileName);

        $written = $this->writeConfig($configFile, $profileData, $output);
        if (!$written) {
            return Command::FAILURE;
        }

        $output->writeln("<info>phpdup</info> config written: " . OutputFormatter::escape($configFile));

        // once-056 (E-24): first-run guidance. A root phpdup.json is never
        // auto-discovered — settings reach a run only through -c/--config
        // (README "Project config" is the law text, ConfigLoader the
        // evidence: the config layer runs only when --config names a file).
        // Stopping at the write notice left the scaffold silently inert, so
        // the success leg closes with the binding flag instead.
        $output->writeln('<comment>phpdup init: this file is not auto-discovered — pass it with -c phpdup.json (e.g. bin/phpdup analyze src/ -c phpdup.json)</comment>');
        return Command::SUCCESS;
    }

    /**
     * Write the phpdup.json file from profile data.
     *
     * @param array<string, mixed> $profileData
     * @return bool true on success, false on failure
     */
    private function writeConfig(string $path, array $profileData, OutputInterface $output): bool
    {
        // shell-S40 (php-dup-finder-shell-041): the target must not be a
        // symlink. The old direct file_put_contents() wrote THROUGH the link,
        // so a planted phpdup.json -> any writable file let `init --force`
        // silently replace bytes the user never pointed the command at.
        // Refuse on the link itself, before anything opens or writes the path.
        if (is_link($path)) {
            $output->writeln("<error>phpdup init: refusing to write through symlinked config path " . OutputFormatter::escape($path) . "</error>");
            return false;
        }

        $exclude = $profileData['exclude'] ?? null;
        $kinds = $profileData['kinds'] ?? null;
        $minBlockSize = $profileData['min_block_size'] ?? null;
        $minClusterImpact = $profileData['min_cluster_impact'] ?? null;

        $out = [];
        if ($exclude !== null) {
            $out['exclude'] = $exclude;
        }
        if ($kinds !== null) {
            $out['kinds'] = $kinds;
        }
        if ($minBlockSize !== null) {
            $out['min_block_size'] = $minBlockSize;
        }
        if ($minClusterImpact !== null) {
            $out['min_cluster_impact'] = $minClusterImpact;
        }

        // shell-S50 (json-venue consolidation): the config document rides the
        // shared venue — the record voice, the same posture output-S19 gave
        // the baseline writer: invalid UTF-8 in a custom profile pack's
        // string lands substituted in a still-valid config instead of
        // failing the encode, and a clean document's pretty-print +
        // unescaped-slash bytes are unchanged. The command keeps its
        // graceful bool contract: what substitution cannot save (a
        // hand-edited `1e999` profile literal, INF-class) still answers the
        // old error line instead of crashing the command — the reason the
        // retired `=== false` arm guarded, byte-identical wording.
        try {
            $json = Json::encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        } catch (\JsonException) {
            $output->writeln('<error>phpdup init: failed to encode JSON</error>');
            return false;
        }

        return $this->atomicWrite($path, $json . "\n", $output);
    }

    /**
     * Publish $bytes at $path atomically: write a unique same-directory temp,
     * verify it in full, rename onto the target. A reader on the final path
     * never observes a half-written config, and a failed publish leaves the
     * target (if any) untouched with zero temp residue.
     *
     * shell-S40 shape decision (shell-S38 precedent, db15c50): the inline
     * `.tmp.<bin2hex(random_bytes(8))>` + rename-after-verify form, with NO
     * dependency on once-S108's src/Util seam (that seat is live; this write
     * leg is a re-home candidate when it lands — rider in the impl report).
     * EXDEV note: init writes into the project directory (cwd) and the temp
     * is created beside its target, so the rename cannot cross a mount; no
     * copy fallback — that would reintroduce the non-atomic clobber.
     */
    private function atomicWrite(string $path, string $bytes, OutputInterface $output): bool
    {
        // Mode preservation: a direct write onto an existing file never
        // re-modded it, and rename() publishes the temp's creation mode —
        // carry the current target mode onto the temp before the rename.
        // A fresh target keeps the mode file_put_contents always gave it
        // (0666 & ~umask, same directory, same creation call).
        $targetMode = @fileperms($path);

        $tmpPath = $path . '.tmp.' . bin2hex(random_bytes(8));
        $published = @file_put_contents($tmpPath, $bytes) === strlen($bytes);
        if ($published && is_int($targetMode)) {
            $published = @chmod($tmpPath, $targetMode & 0o777);
        }
        if ($published) {
            $published = @rename($tmpPath, $path);
        }
        if (!$published) {
            @unlink($tmpPath); // failed publish leaves nothing at the final path and no residue
            $output->writeln("<error>phpdup init: failed to write " . OutputFormatter::escape($path) . "</error>");
            return false;
        }

        return true;
    }
}
