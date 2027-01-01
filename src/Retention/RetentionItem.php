<?php

namespace EduKSX\Core\Retention;

/**
 * Datensatz, dessen Frist abgelaufen ist (#595).
 *
 * @experimental
 */
final readonly class RetentionItem
{
    /**
     * @param  string  $id  technische ID, bei {@see RetentionCategory::resource()} dieselbe wie bei der Einschränkung
     * @param  string  $dueOn  Tag, an dem die Frist abgelaufen ist (JJJJ-MM-TT)
     */
    public function __construct(public string $id, public string $dueOn) {}
}
