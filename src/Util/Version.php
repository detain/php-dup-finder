<?php
declare(strict_types=1);

namespace Phpdup\Util;

/**
 * The single source of tool-version identity: one tag-bound constant.
 *
 * Two drifts made this class. The first was format drift
 * (php-dup-finder-output-038): five reporters carried hand-copied
 * literals — JSON and timeseries stamped one value while SARIF,
 * GitLab SAST and Checkstyle stamped another — so a single run
 * reported two tool versions depending on output format; every
 * payload now reads this class. The second was identity drift
 * (php-dup-finder-once-124): the constant sat at a detached `0.1.0`
 * while the repository's only release tag said `v1.0.0`, so the
 * update gate's forward-only comparison could never prove "up to
 * date" and report payloads, the tag, and the running binary told
 * three different stories.
 *
 * Parity law: `STRING` is bound to the release tag. The value must
 * equal the version core of the tag `git describe --tags --abbrev=0`
 * resolves at HEAD, and the `version-parity` job in
 * .github/workflows/ci.yml fails the build when the two diverge —
 * or when HEAD reaches no tag at all, because an identity that can
 * be proved against nothing is not an identity. Releasing therefore
 * moves the tag and the constant in the same change, and the golden
 * snapshots carry the new value verbatim (they are regenerated with
 * UPDATE_SNAPSHOTS=1, never hand-edited).
 */
final class Version
{
    /**
     * Tool version emitted by every report payload, `--version`, and
     * the self:update gate — the one live identity constant, bound to
     * the release tag by the version-parity CI job.
     */
    public const STRING = "1.0.0";

    /**
     * The release tag this constant claims to ship as: the exact
     * spelling `git describe --tags --abbrev=0` must return on any
     * commit the parity gate runs against.
     */
    public static function expectedReleaseTag(): string
    {
        return 'v' . self::STRING;
    }
}
