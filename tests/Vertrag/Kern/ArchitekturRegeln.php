<?php

namespace EduKSX\Core\Tests\Vertrag\Kern;

use PHPat\Selector\Selector;
use PHPat\Test\Builder\Rule;
use PHPat\Test\PHPat;

/**
 * Architekturregeln (#99), geprüft von PHPStan mit phpat (`composer analyse`): Core bleibt ein Baukasten ohne
 * Fachcode der Module und ohne Abhängigkeit auf Tests; Testhilfen in `Testing` sind nur für Tests da.
 */
final class ArchitekturRegeln
{
    public function test_core_kennt_keine_tests(): Rule
    {
        return PHPat::rule()
            ->classes(Selector::inNamespace('EduKSX\Core'))
            ->excluding(Selector::inNamespace('EduKSX\Core\Tests'))
            ->shouldNotDependOn()
            ->classes(Selector::inNamespace('EduKSX\Core\Tests'))
            ->because('src/ darf nicht von tests/ abhängen');
    }

    public function test_core_kennt_keine_module(): Rule
    {
        return PHPat::rule()
            ->classes(Selector::inNamespace('EduKSX\Core'))
            ->excluding(Selector::inNamespace('EduKSX\Core\Tests'))
            ->shouldNotDependOn()
            ->classes(Selector::inNamespace('App'), Selector::inNamespace('/^EduKSX\\\\(?!Core(\\\\|$))/', true))
            ->because('Bausteine kennen keinen Fachcode einzelner Module (Nichtziel in AGENTS.md)');
    }

    public function test_passkeys_ohne_metadatendienst(): Rule
    {
        return PHPat::rule()
            ->classes(Selector::inNamespace('EduKSX\Core'))
            ->excluding(Selector::inNamespace('EduKSX\Core\Tests'))
            ->shouldNotDependOn()
            ->classes(Selector::inNamespace('Webauthn\MetadataService'))
            ->because('Passkeys arbeiten ohne Netzwerkzugriff, kein Metadatendienst (KONZEPT-ANMELDUNG PK8, #351)');
    }

    public function test_testhilfen_nur_in_tests(): Rule
    {
        return PHPat::rule()
            ->classes(Selector::inNamespace('EduKSX\Core'))
            ->excluding(Selector::inNamespace('EduKSX\Core\Testing'), Selector::inNamespace('EduKSX\Core\Tests'))
            ->shouldNotDependOn()
            ->classes(Selector::inNamespace('EduKSX\Core\Testing'), Selector::inNamespace('PHPUnit'), Selector::inNamespace('Orchestra'))
            ->because('Testhilfen und Testwerkzeuge gehören nicht in den Laufzeitcode');
    }
}
