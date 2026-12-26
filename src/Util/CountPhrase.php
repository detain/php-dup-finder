<?php
declare(strict_types=1);

namespace Phpdup\Util;

/**
 * Shared prose phrases for headline counts (ui-grammar: canonical home of
 * the p0c-m2 rule first introduced as CliReporter::fileCount in cb64cdd).
 *
 * Prose render surfaces must agree on grammar: a lone offender reads
 * "1 file", never "1 files". Labelled columnar lines ("files  4 scanned")
 * keep fixed header nouns and are NOT candidates for these phrases.
 *
 * once-S21a (php-dup-finder-once-043) gives the law its users: noun() and
 * phrase() are the ONE shared pluralizer seam — every headline site that
 * once hand-rolled '%d files' or the lazy '%d file(s)' now composes
 * through it. The swept vocabulary is regular -s plurals (file, block,
 * cluster, line, path, root, hole, change, finding, declaration, site,
 * pair, dir — compounds like 'duplicated line' inflect on the head noun,
 * which is why callers pass the whole singular phrase).
 */
final class CountPhrase
{
    /**
     * Count-agreed bare noun — for sites where the article or the number
     * stands outside the phrase ("the named scan root", "the named scan
     * roots"). Singular exactly at one, regular -s plural otherwise.
     */
    public static function noun(int $count, string $singular): string
    {
        return $count === 1 ? $singular : $singular . 's';
    }

    /**
     * Rendered "N noun" headline phrase — singular exactly at one. This is
     * the shared pluralizer seam; the old per-site '%d files' / '%d file(s)'
     * spellings are the violations it retires.
     */
    public static function phrase(int $count, string $singular): string
    {
        return sprintf('%d %s', $count, self::noun($count, $singular));
    }

    /** Rendered "N file"/"N files" phrase, singular exactly at one. */
    public static function files(int $count): string
    {
        return self::phrase($count, 'file');
    }

    /**
     * Count-agreed "N noun verb" clause for IRREGULAR nouns (E-37
     * owner-LOW ruling, carried by RIDER-B): the regular -s sweep above
     * cannot route 'copy' (it would mint 'copys'), so the entry carries
     * both noun spellings and agrees the verb with the number — the
     * plural verb is the bare stem and the singular rides a regular
     * 's'. Singular exactly at one: "1 inline copy remains",
     * "3 inline copies remain".
     *
     * @param string $singular noun spelling at exactly one ('inline copy')
     * @param string $plural   noun spelling elsewhere ('inline copies')
     * @param string $verb     plural verb stem ('remain')
     */
    public static function irregularClause(int $count, string $singular, string $plural, string $verb): string
    {
        return $count === 1
            ? '1 ' . $singular . ' ' . $verb . 's'
            : $count . ' ' . $plural . ' ' . $verb;
    }
}
