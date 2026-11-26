<?php

declare(strict_types=1);

use Arkitect\ClassSet;
use Arkitect\CLI\Config;
use Arkitect\Expression\ForClasses\DependsOnlyOnTheseNamespaces;
use Arkitect\Expression\ForClasses\IsFinal;
use Arkitect\Expression\ForClasses\IsNotEnum;
use Arkitect\Expression\ForClasses\IsNotInterface;
use Arkitect\Expression\ForClasses\NotDependsOnTheseNamespaces;
use Arkitect\Expression\ForClasses\NotResideInTheseNamespaces;
use Arkitect\Expression\ForClasses\ResideInOneOfTheseNamespaces;
use Arkitect\Rules\Rule;

/*
 * Dependency rules from docs/DESIGN.md §3. They cover Modules\Invoices only:
 * Notifications crosses its own layers and is not ours to change.
 * PHP core classes are never counted as dependencies by phparkitect.
 */
return static function (Config $config): void {
    $invoices = ClassSet::fromDir(__DIR__.'/src/Modules/Invoices');

    $rules = [];

    $rules[] = Rule::allClasses()
        ->that(new ResideInOneOfTheseNamespaces('Modules\Invoices\Domain'))
        ->should(new DependsOnlyOnTheseNamespaces(['Modules\Invoices\Domain', 'Ramsey\Uuid']))
        ->because('the domain is plain PHP: no framework, no other layers or modules');

    $rules[] = Rule::allClasses()
        ->that(new ResideInOneOfTheseNamespaces('Modules\Invoices\Domain'))
        ->andThat(new IsNotInterface)
        ->andThat(new IsNotEnum)
        ->should(new IsFinal)
        ->because('domain classes are not designed for inheritance');

    $rules[] = Rule::allClasses()
        ->that(new ResideInOneOfTheseNamespaces('Modules\Invoices\Application'))
        ->should(new DependsOnlyOnTheseNamespaces([
            'Modules\Invoices\Application',
            'Modules\Invoices\Domain',
            'Ramsey\Uuid',
            'Psr\Log',
        ]))
        ->because('use cases depend on the domain and their own ports, not on the framework');

    $rules[] = Rule::allClasses()
        ->that(new ResideInOneOfTheseNamespaces('Modules\Invoices'))
        ->should(new NotDependsOnTheseNamespaces([
            'Modules\Notifications\Application',
            'Modules\Notifications\Infrastructure',
            'Modules\Notifications\Presentation',
        ]))
        ->because('only Modules\Notifications\Api is public');

    $rules[] = Rule::allClasses()
        ->that(new ResideInOneOfTheseNamespaces('Modules\Invoices'))
        ->andThat(new NotResideInTheseNamespaces('Modules\Invoices\Infrastructure'))
        ->should(new NotDependsOnTheseNamespaces(['Modules\Notifications']))
        ->because('only the Infrastructure adapter may talk to Notifications (ADR-7)');

    $rules[] = Rule::allClasses()
        ->that(new ResideInOneOfTheseNamespaces('Modules\Invoices\Presentation'))
        ->should(new NotDependsOnTheseNamespaces(['Modules\Invoices\Infrastructure']))
        ->because('controllers talk to use cases, not to persistence or adapters');

    $config->add($invoices, ...$rules);
};
