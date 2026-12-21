<?php
/** Separate discovery from member refresh and deletion. */

declare(strict_types=1);

namespace Hexa\JpnTools\VerifiedProfiles;

/** A source yields opaque public references, never private account identifiers. */
interface MemberSource
{
    /** Return the next bounded page of references for this site. */
    public function discover(): array;
}
