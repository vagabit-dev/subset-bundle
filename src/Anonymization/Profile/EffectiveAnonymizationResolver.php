<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Anonymization\Profile;

use Vagabit\SubsetBundle\Anonymization\AnonymizationConfig;
use Vagabit\SubsetBundle\Anonymization\Scope\AnonymizationScope;
use Vagabit\SubsetBundle\Config\DumpConfig;

final class EffectiveAnonymizationResolver
{
    public function __construct(
        private readonly ProfileRegistry $profiles,
        private readonly ProfileCompiler $compiler,
    ) {
    }

    public function resolve(DumpConfig $dump, AnonymizationConfig $global, ?AnonymizationScope $scope = null): ?AnonymizationConfig
    {
        if ($dump->plain || $dump->profile === 'none') {
            return null;
        }

        $effective = $global;
        if ($dump->profile !== null) {
            $effective = $effective->merge($this->compiler->compile($this->profiles->get($dump->profile), $scope));
        }

        $effective = $effective->merge($dump->anonymization);
        if ($dump->overrides !== null) {
            $effective = $effective->merge($dump->overrides);
        }

        if ($scope !== null) {
            $suppressedFields = $effective->suppressedFields;
            foreach ($effective->entities as $class => $fields) {
                $scopedEntity = $scope->entities[$class] ?? null;
                if ($scopedEntity === null) {
                    continue;
                }
                foreach ($fields as $field => $_rule) {
                    if (!array_key_exists($field, $scopedEntity->fields)) {
                        $suppressedFields[$class][$field] = true;
                    }
                }
            }
            $effective = new AnonymizationConfig($effective->secret, $effective->defaultRule, $effective->entities, $suppressedFields, $effective->tables);
        }

        return $effective;
    }
}