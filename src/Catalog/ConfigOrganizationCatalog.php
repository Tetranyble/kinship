<?php

namespace Tetranyble\Kinship\Catalog;

use RuntimeException;

final class ConfigOrganizationCatalog
{
    /** @return array{unit_types: array<string,string>, units: array<string,array{name:string,type:string,parent:?string}>, positions: array<string,array<string,string>>, position_roles: array<string,array<string,array<string,bool>>>} */
    public function definitions(): array
    {
        $types = $this->names(config('kinship.organization.catalog.unit_types', []));
        $raw = config('kinship.organization.catalog.units', []);
        if (! is_array($raw)) {
            throw new RuntimeException('Kinship organization units must be a slug-keyed array.');
        }
        $units = [];
        foreach ($raw as $slug => $unit) {
            $this->validateSlug($slug);
            if (! is_array($unit) || ! is_string($unit['type'] ?? null) || ! isset($types[$unit['type']])
                || ! array_key_exists('parent', $unit) || ($unit['parent'] !== null && ! is_string($unit['parent']))) {
                throw new RuntimeException("Invalid Kinship unit definition [{$slug}].");
            }
            $units[$slug] = ['name' => $this->validateName($unit['name'] ?? null), 'type' => $unit['type'], 'parent' => $unit['parent']];
        }
        $ordered = [];
        while (count($ordered) < count($units)) {
            $before = count($ordered);
            foreach ($units as $slug => $unit) {
                if (! isset($ordered[$slug]) && ($unit['parent'] === null || isset($ordered[$unit['parent']]))) {
                    $ordered[$slug] = $unit;
                }
            }
            if (count($ordered) === $before) {
                throw new RuntimeException('Kinship organization catalog contains a missing parent or circular hierarchy.');
            }
        }
        $rawPositions = config('kinship.organization.catalog.positions', []);
        if (! is_array($rawPositions)) {
            throw new RuntimeException('Kinship organization positions must be grouped by unit slug.');
        }
        $positions = [];
        foreach ($rawPositions as $unit => $entries) {
            if (! isset($ordered[$unit])) {
                throw new RuntimeException("Unknown Kinship position unit [{$unit}].");
            }
            $positions[$unit] = $this->names($entries);
        }

        $mappings = config('kinship.organization.catalog.position_roles', []);
        if (! is_array($mappings)) {
            throw new RuntimeException('Invalid position role matrix.');
        }
        foreach ($mappings as $unit => $entries) {
            if (! isset($positions[$unit]) || ! is_array($entries)) {
                throw new RuntimeException('Unknown position role unit.');
            }
            foreach ($entries as $position => $roles) {
                if (! isset($positions[$unit][$position]) || ! is_array($roles)) {
                    throw new RuntimeException('Unknown position role mapping.');
                }
                foreach ($roles as $role => $descendants) {
                    if (! is_string($role) || trim($role) !== $role || $role === '' || ! is_bool($descendants)) {
                        throw new RuntimeException('Position roles must map exact role names to a descendant boolean.');
                    }
                }
            }
        }

        return ['unit_types' => $types, 'units' => $ordered, 'positions' => $positions, 'position_roles' => $mappings];
    }

    /** @return array<string,string> */
    private function names(mixed $entries): array
    {
        if (! is_array($entries)) {
            throw new RuntimeException('Kinship organization catalog entries must be slug-keyed arrays.');
        }
        $result = [];
        foreach ($entries as $slug => $name) {
            $this->validateSlug($slug);
            $result[$slug] = $this->validateName($name);
        }

        return $result;
    }

    private function validateSlug(mixed $slug): void
    {
        if (! is_string($slug) || strlen($slug) > 191 || ! preg_match('/^[a-z][a-z0-9]*(?:[-_][a-z0-9]+)*$/D', $slug)) {
            throw new RuntimeException('Invalid Kinship organization catalog slug.');
        }
    }

    private function validateName(mixed $name): string
    {
        if (! is_string($name) || trim($name) === '' || preg_match('/^.{1,255}$/usD', $name) !== 1) {
            throw new RuntimeException('Invalid Kinship organization catalog name.');
        }

        return $name;
    }
}
