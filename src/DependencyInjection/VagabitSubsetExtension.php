<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\DependencyInjection;

use Symfony\Component\Config\Definition\Processor;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Extension\Extension;
use Symfony\Component\DependencyInjection\Exception\ParameterNotFoundException;
use Symfony\Component\DependencyInjection\Loader\PhpFileLoader;
use Vagabit\SubsetBundle\Anonymization\FieldAnonymizerInterface;
use Vagabit\SubsetBundle\Config\DumpProviderInterface;
use Vagabit\SubsetBundle\Exporter\DumpExporterInterface;
use Vagabit\SubsetBundle\Selection\IdSelectorInterface;

final class VagabitSubsetExtension extends Extension
{
    /** @param list<array<string, mixed>> $configs */
    public function load(array $configs, ContainerBuilder $container): void
    {
        $config = (new Processor())->processConfiguration(new Configuration(), $configs);
        $configDirectoryEnabled = $config['config_dir'] !== null;
        $configDir = $this->resolveConfigDir($configDirectoryEnabled ? $config['config_dir'] : '%kernel.project_dir%/config/subset', $container);
        $directoryConfig = $configDirectoryEnabled
            ? (new ConfigDirLoader())->load($configDir, $config['dumps'], $config['anonymization_profiles'], $container)
            : ['dumps' => $config['dumps'], 'profiles' => $config['anonymization_profiles']];
        $config['dumps'] = $directoryConfig['dumps'];
        $config['anonymization_profiles'] = $directoryConfig['profiles'];
        $this->validateProfileAssignments($config['dumps'], $config['anonymization_profiles']);

        $container->registerForAutoconfiguration(DumpProviderInterface::class)->addTag(DumpProviderInterface::class);
        $container->registerForAutoconfiguration(IdSelectorInterface::class)->addTag(IdSelectorInterface::class);
        $container->registerForAutoconfiguration(FieldAnonymizerInterface::class)->addTag(FieldAnonymizerInterface::class);
        $container->registerForAutoconfiguration(DumpExporterInterface::class)->addTag(DumpExporterInterface::class);
        $container->setParameter('vagabit_subset.output_dir', $config['output_dir']);
        $container->setParameter('vagabit_subset.config_dir', $configDir);
        $container->setParameter('vagabit_subset.config_dir_enabled', $configDirectoryEnabled);
        $container->setParameter('vagabit_subset.format', $config['format']);
        $container->setParameter('vagabit_subset.csv_null_value', $config['csv_null_value']);
        $container->setParameter('vagabit_subset.options', $container->getParameterBag()->resolveValue($config['options']));
        $container->setParameter('vagabit_subset.anonymization', $container->getParameterBag()->resolveValue($config['anonymization']));
        $container->setParameter('vagabit_subset.anonymization_profiles', $container->getParameterBag()->resolveValue($config['anonymization_profiles']));
        $container->setParameter('vagabit_subset.incremental.enabled', $config['incremental']['enabled']);
        $container->setParameter('vagabit_subset.incremental.manifest_dir', $config['incremental']['manifest_dir']);
        $container->setParameter('vagabit_subset.dumps', $this->createDumps($config, $container));

        $loader = new PhpFileLoader($container, new FileLocator(__DIR__.'/../../config'));
        $loader->load('services.php');
    }

    public function getAlias(): string
    {
        return 'vagabit_subset';
    }

    /** @param array<string, mixed> $config @return array<string, array<string, mixed>> */
    private function createDumps(array $config, ContainerBuilder $container): array
    {
        $dumps = [];
        foreach ($config['dumps'] as $name => $dump) {
            $options = array_replace($config['options'], $dump['options'] ?? []);
            $outputFile = $dump['output_file'] ?? null;
            $outputDirectory = $outputFile === null ? ($dump['output_dir'] ?? $config['output_dir']) : null;
            $entities = $dump['entities'] ?? [];
            foreach ($entities as &$entity) {
                if (isset($entity['ids_file'])) {
                    $entity['ids_file'] = $container->getParameterBag()->resolveValue($entity['ids_file']);
                }
                if (isset($entity['selector_options']) && is_array($entity['selector_options'])) {
                    $entity['selector_options'] = $container->getParameterBag()->resolveValue($entity['selector_options']);
                }
            }
            unset($entity);
            $tables = $dump['tables'] ?? [];
            foreach ($tables as &$table) {
                if (isset($table['ids_file'])) {
                    $table['ids_file'] = $container->getParameterBag()->resolveValue($table['ids_file']);
                }
            }
            unset($table);
            $anonymization = $dump['anonymization'] ?? [];
            $profile = $anonymization['profile'] ?? null;
            unset($anonymization['profile']);
            $dumps[$name] = [
                'entity_manager' => (string) ($dump['entity_manager'] ?? 'default'),
                'format' => $dump['format'] ?? $config['format'],
                'entities' => $entities,
                'tables' => $tables,
                'output_directory' => $outputDirectory === null ? null : $container->getParameterBag()->resolveValue($outputDirectory),
                'output_file' => $outputFile === null ? null : $container->getParameterBag()->resolveValue($outputFile),
                'options' => $options,
                'anonymization' => $container->getParameterBag()->resolveValue($anonymization),
                'profile' => $profile,
                'plain' => $profile === 'none',
                'allow_plain' => $dump['allow_plain'] ?? false,
                'anonymization_overrides' => $container->getParameterBag()->resolveValue($dump['anonymization_overrides'] ?? []),
                'incremental_default_mode' => $dump['incremental']['default_mode'] ?? null,
            ];
        }

        return $dumps;
    }

    private function resolveConfigDir(string $configDir, ContainerBuilder $container): string
    {
        try {
            $resolved = $container->getParameterBag()->resolveValue($configDir);
        } catch (ParameterNotFoundException) {
            $resolved = $configDir;
        }

        if (!is_string($resolved)) {
            throw new \InvalidArgumentException('The config_dir option must resolve to a directory path.');
        }

        return $resolved;
    }

    /** @param array<string, array<string, mixed>> $dumps @param array<string, array<string, mixed>> $profiles */
    private function validateProfileAssignments(array $dumps, array $profiles): void
    {
        foreach ($dumps as $name => $dump) {
            $profile = $dump['anonymization']['profile'] ?? null;
            if ($profile !== null && $profile !== 'none' && !array_key_exists($profile, $profiles)) {
                throw new \InvalidArgumentException(sprintf('Dump "%s" references unknown anonymization profile "%s".', $name, $profile));
            }
        }
    }
}