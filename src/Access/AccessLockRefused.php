<?php

namespace EduKSX\Core\Access;

use RuntimeException;

/**
 * Das Sperren oder Entsperren einer Rolle oder eines Kontos ist nicht zulässig. Die Verstösse stehen als Texte in
 * `$problems`; sie nennen Regeln, keine Konten und keine IDs. Folge ist immer: nichts geändert (R34).
 *
 * @experimental
 */
final class AccessLockRefused extends RuntimeException
{
    /** @param  list<string>  $problems */
    public function __construct(public readonly array $problems)
    {
        parent::__construct('Sperre abgewiesen.');
    }
}
