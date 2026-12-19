<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Selection;

final class IdListParser
{
    /** @return list<string|array<string, string>> */
    public function parse(string $ids): array
    {
        $items = explode(',', $ids);
        $parsed = [];
        foreach ($items as $item) {
            $item = trim($item);
            if ($item === '') {
                throw new \InvalidArgumentException('The --ids option cannot contain empty items.');
            }

            if (!str_contains($item, '=')) {
                $parsed[] = $item;

                continue;
            }

            $composite = [];
            foreach (explode(';', $item) as $pair) {
                $pair = trim($pair);
                $separator = strpos($pair, '=');
                if ($separator === false) {
                    throw new \InvalidArgumentException(sprintf('Composite ID item "%s" must contain field=value pairs separated by semicolons.', $item));
                }

                $field = trim(substr($pair, 0, $separator));
                $value = trim(substr($pair, $separator + 1));
                if ($field === '' || $value === '' || array_key_exists($field, $composite)) {
                    throw new \InvalidArgumentException(sprintf('Composite ID item "%s" contains an empty or duplicate field/value pair.', $item));
                }

                $composite[$field] = $value;
            }

            $parsed[] = $composite;
        }

        return $parsed;
    }
}