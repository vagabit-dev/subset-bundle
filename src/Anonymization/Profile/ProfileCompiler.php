<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Anonymization\Profile;

use Vagabit\SubsetBundle\Anonymization\AnonymizationConfig;
use Vagabit\SubsetBundle\Anonymization\Scope\AnonymizationScope;

final class ProfileCompiler
{
    public function compile(AnonymizationProfile $profile, ?AnonymizationScope $scope = null): AnonymizationConfig
    {
        $entities = [];
        $suppressedFields = [];
        foreach ($profile->entities as $class => $entity) {
            $scopedEntity = $scope?->entities[$class] ?? null;
            if ($scope !== null && $scopedEntity === null) {
                continue;
            }
            $implicitKeep = array_fill_keys($scopedEntity?->implicitKeep ?? [], true);
            foreach ($entity->fields as $field => $profileField) {
                if ($scopedEntity !== null && !array_key_exists($field, $scopedEntity->fields)) {
                    $suppressedFields[$class][$field] = true;
                    continue;
                }
                if ($profileField->classification === FieldClassification::Rule && !isset($implicitKeep[$field])) {
                    $entities[$class][$field] = $profileField->rule;
                }
                $suppressedFields[$class][$field] = $profileField->classification !== FieldClassification::Rule || isset($implicitKeep[$field]);
            }
        }

        foreach ($scope?->entities ?? [] as $class => $scopedEntity) {
            $profileFields = $profile->entities[$class]->fields ?? [];
            $implicitKeep = array_fill_keys($scopedEntity->implicitKeep, true);
            foreach ($scopedEntity->fields as $field => $_type) {
                if (isset($implicitKeep[$field]) || !isset($profileFields[$field])) {
                    $suppressedFields[$class][$field] = true;
                }
            }
        }

        $tables = [];
        foreach ($profile->tables as $tableName => $tableProfile) {
            foreach ($tableProfile->columns as $column => $profileField) {
                if ($profileField->classification === FieldClassification::Rule) {
                    $tables[$tableName][$column] = $profileField->rule;
                }
            }
        }

        return new AnonymizationConfig($profile->secret, $profile->defaultRule, $entities, $suppressedFields, $tables);
    }
}
