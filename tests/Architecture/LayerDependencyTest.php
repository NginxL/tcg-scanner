<?php

declare(strict_types=1);

namespace App\Tests\Architecture;

use PHPat\Selector\Selector;
use PHPat\Test\Builder\BuildStep;
use PHPat\Test\PHPat;

final class LayerDependencyTest
{
    public function testControllersDoNotDependOnConcreteRepositories(): BuildStep
    {
        return PHPat::rule()
            ->classes(Selector::inNamespace('App\Controller'))
            ->shouldNot()->dependOn()
            ->classes(
                Selector::inNamespace('App\Shared\TcgCard\Repository', regex: false),
                Selector::inNamespace('App\User\Repository', regex: false),
            )
            ->excluding(
                Selector::isInterface(),
            )
            ->because('Controllers must depend on repository interfaces, not concrete implementations');
    }

    public function testDomainDoesNotDependOnInfrastructure(): BuildStep
    {
        return PHPat::rule()
            ->classes(
                Selector::inNamespace('App\Shared\TcgCard\ValueObject'),
                Selector::inNamespace('App\Shared\TcgCard\Entity'),
            )
            ->shouldNot()->dependOn()
            ->classes(
                Selector::inNamespace('Doctrine\ORM'),
                Selector::inNamespace('Doctrine\ODM'),
                Selector::inNamespace('Doctrine\DBAL'),
            )
            ->excluding(
                Selector::inNamespace('Doctrine\ORM\Mapping'),
            )
            ->because('Entities and Value Objects must not depend on Doctrine infrastructure directly');
    }

    public function testUseCasesDoNotDependOnControllers(): BuildStep
    {
        return PHPat::rule()
            ->classes(
                Selector::inNamespace('App\TcgCardMatching\UseCase'),
                Selector::inNamespace('App\TcgCardMatching\Query'),
                Selector::inNamespace('App\Import\TcgCard\Service'),
            )
            ->shouldNot()->dependOn()
            ->classes(Selector::inNamespace('App\Controller'))
            ->because('Use cases must not depend on controllers');
    }

    public function testExceptionClassesLiveInExceptionNamespace(): BuildStep
    {
        return PHPat::rule()
            ->classes(
                Selector::AllOf(
                    Selector::inNamespace('App'),
                    Selector::extends(\RuntimeException::class),
                ),
            )
            ->excluding(Selector::inNamespace('/\\\\Exception(\\\\|$)/', regex: true))
            ->shouldNot()->exist()
            ->because('Exception classes must live in an Exception namespace');
    }
}
