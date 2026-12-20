<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Anonymization\Scan;

final class ProfileFileLocator
{
    public function __construct(
        private readonly string $configDirectory,
        private readonly string $projectDirectory,
    ) {
    }

    /** @param list<string> $classes */
    public function entityFile(string $profile, string $class, array $classes): string
    {
        return rtrim($this->configDirectory, DIRECTORY_SEPARATOR)
            .DIRECTORY_SEPARATOR.'anonymization'.DIRECTORY_SEPARATOR.$profile.DIRECTORY_SEPARATOR
            .$this->relativeEntityPath($class, $classes).'.yaml';
    }

    /** @param list<string> $classes */
    public function pendingFile(string $profile, string $class, array $classes, string $target): string
    {
        $relative = $this->relativeEntityPath($class, $classes).'.pending.yaml';
        if ($target === 'dir') {
            return rtrim($this->configDirectory, DIRECTORY_SEPARATOR)
                .DIRECTORY_SEPARATOR.'anonymization'.DIRECTORY_SEPARATOR.$profile.DIRECTORY_SEPARATOR.$relative;
        }

        return rtrim($this->configDirectory, DIRECTORY_SEPARATOR)
            .DIRECTORY_SEPARATOR.'pending'.DIRECTORY_SEPARATOR.$profile.DIRECTORY_SEPARATOR.$relative;
    }

    public function pendingDirectory(string $profile, string $target): string
    {
        $directory = $target === 'dir'
            ? $this->configDirectory.DIRECTORY_SEPARATOR.'anonymization'.DIRECTORY_SEPARATOR.$profile
            : $this->configDirectory.DIRECTORY_SEPARATOR.'pending'.DIRECTORY_SEPARATOR.$profile;

        return rtrim($directory, DIRECTORY_SEPARATOR);
    }

    public function tableFile(string $profile): string
    {
        return rtrim($this->configDirectory, DIRECTORY_SEPARATOR)
            .DIRECTORY_SEPARATOR.'anonymization'.DIRECTORY_SEPARATOR.$profile.DIRECTORY_SEPARATOR.'tables.yaml';
    }

    public function tablePendingFile(string $profile, string $target): string
    {
        $directory = $target === 'dir'
            ? $this->configDirectory.DIRECTORY_SEPARATOR.'anonymization'.DIRECTORY_SEPARATOR.$profile
            : $this->configDirectory.DIRECTORY_SEPARATOR.'pending'.DIRECTORY_SEPARATOR.$profile;

        return rtrim($directory, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.'tables.pending.yaml';
    }

    public function configProfileFile(): string
    {
        return rtrim($this->projectDirectory, DIRECTORY_SEPARATOR)
            .DIRECTORY_SEPARATOR.'config'.DIRECTORY_SEPARATOR.'packages'.DIRECTORY_SEPARATOR.'subset_anonymization.yaml';
    }

    /** @param list<string> $classes */
    private function relativeEntityPath(string $class, array $classes): string
    {
        $short = $this->shortName($class);
        $collisions = array_values(array_filter($classes, fn (string $candidate): bool => $this->shortName($candidate) === $short));
        if (count($collisions) < 2) {
            return $short;
        }

        $namespace = $this->namespaceSegments($class);
        $common = $namespace;
        foreach ($collisions as $collision) {
            $candidateNamespace = $this->namespaceSegments($collision);
            $length = 0;
            while (isset($common[$length], $candidateNamespace[$length]) && $common[$length] === $candidateNamespace[$length]) {
                ++$length;
            }
            $common = array_slice($common, 0, $length);
        }
        $relativeNamespace = array_slice($namespace, count($common));

        return implode(DIRECTORY_SEPARATOR, [...$relativeNamespace, $short]);
    }

    /** @return list<string> */
    private function namespaceSegments(string $class): array
    {
        $segments = explode('\\', ltrim($class, '\\'));
        array_pop($segments);

        return $segments;
    }

    private function shortName(string $class): string
    {
        $segments = explode('\\', ltrim($class, '\\'));

        return (string) end($segments);
    }
}