<?php

namespace MM\Meros\Support;

use Illuminate\Validation\ValidationException;
use MM\Meros\Contracts\Features\Components\Form as FormComponent;
use MM\Meros\Contracts\Providers\FeatureProvider;

/**
 * Merges named form components without moving or removing existing components.
 */
final class MerosAPITemplateStructure {
    private array $templateFields = [];
    private array $templateGroups = [];
    private array $existingFields = [];
    private array $existingGroups = [];
    private array $submittedFields = [];
    private array $submittedGroups = [];

    /**
     * Indexes the template and existing structure for lock and duplicate checks.
     *
     * @param array $templateRows The selected template's rows.
     * @param array $existingRows The post's current rows.
     * @param array $settings The selected template's permissions.
     * @param FeatureProvider|null $provider The provider used for automatic row layout.
     * @return void
     */
    public function __construct(array $templateRows, array $existingRows, private array $settings, private ?FeatureProvider $provider = null) {
        $this->indexRows($templateRows, $this->templateFields, $this->templateGroups);
        $this->indexRows($existingRows, $this->existingFields, $this->existingGroups);
    }

    /**
     * Applies supplied rows by name, retaining omitted components and their positions.
     *
     * @param array $existingRows The current rows.
     * @param array $submittedRows The submitted component patches.
     * @return array
     */
    public function merge(array $existingRows, array $submittedRows): array {
        return $this->mergeRows($existingRows, $submittedRows, '');
    }

    /**
     * Indexes fields and groups globally, rejecting ambiguous component names.
     *
     * @param array $rows The rows to index.
     * @param array $fields The field index.
     * @param array $groups The group index.
     * @param string $parent The enclosing group name.
     * @return void
     */
    private function indexRows(array $rows, array &$fields, array &$groups, string $parent = ''): void {
        foreach ($rows as $row) {
            $group = $row['childGroup'] ?? null;

            if (is_array($group) && $group !== []) {
                $name = $group['name'] ?? '';

                if (!is_string($name) || $name === '' || isset($groups[$name])) {
                    $this->fail('Template and existing groups must have unique, non-empty names.');
                }

                $groups[$name] = ['component' => $group, 'parent' => $parent];
                $this->indexRows($group['rows'] ?? [], $fields, $groups, $name);
                continue;
            }

            foreach ($row['fields'] ?? [] as $field) {
                $name = $field['name'] ?? '';

                if (!is_string($name) || $name === '' || isset($fields[$name])) {
                    $this->fail('Template and existing fields must have unique, non-empty names.');
                }

                $fields[$name] = ['component' => $field, 'parent' => $parent];
            }
        }
    }

    /**
     * Merges rows at one group level while preserving existing row positions.
     *
     * @param array $rows Existing rows.
     * @param array $patches Submitted rows.
     * @param string $parent The enclosing group name.
     * @return array
     */
    private function mergeRows(array $rows, array $patches, string $parent): array {
        foreach ($patches as $patch) {
            $group = $patch['childGroup'] ?? null;

            if (is_array($group) && $group !== [] && !empty($patch['fields'])) {
                $this->fail('A row cannot contain both a group and fields.');
            }

            if (is_array($group) && $group !== []) {
                $name = $group['name'] ?? '';

                if (!is_string($name) || $name === '' || isset($this->submittedGroups[$name])) {
                    $this->fail('Submitted groups must have unique, non-empty names.');
                }

                $this->submittedGroups[$name] = true;
                $found = null;

                foreach ($rows as $index => $row) {
                    if (($row['childGroup']['name'] ?? null) === $name) {
                        $found = $index;
                        break;
                    }
                }

                if ($found === null) {
                    if (isset($this->existingGroups[$name])) {
                        $this->fail("Moving group '{$name}' is not supported by a structure merge.");
                    }

                    $this->ensureAddAllowed();
                    $group['rows'] = $this->mergeRows([], $group['rows'] ?? [], $name);
                    $patch['childGroup'] = $group;
                    $rows[] = $patch;
                    continue;
                }

                $current = $rows[$found]['childGroup'];
                $template = $this->templateGroups[$name]['component'] ?? null;
                $this->checkProperties($current, $group, $template, ['rows'], "group '{$name}'");
                $children = $this->mergeRows($current['rows'] ?? [], $group['rows'] ?? [], $name);
                unset($group['rows']);
                $rows[$found]['childGroup'] = array_replace($current, $group, ['rows' => $children]);
                continue;
            }

            $newFields = [];
            $targetRows = [];

            foreach ($patch['fields'] ?? [] as $field) {
                $name = $field['name'];

                if (isset($this->submittedFields[$name])) {
                    $this->fail("Field '{$name}' occurs more than once in the submitted structure.");
                }

                $this->submittedFields[$name] = true;
                $found = null;

                foreach ($rows as $rowIndex => $row) {
                    foreach ($row['fields'] ?? [] as $fieldIndex => $existing) {
                        if (($existing['name'] ?? null) === $name) {
                            $found = [$rowIndex, $fieldIndex];
                            break 2;
                        }
                    }
                }

                if ($found === null) {
                    if (isset($this->existingFields[$name])) {
                        $this->fail("Moving field '{$name}' is not supported by a structure merge.");
                    }

                    $this->ensureAddAllowed();
                    $newFields[] = $field;
                    continue;
                }

                [$rowIndex, $fieldIndex] = $found;
                $current = $rows[$rowIndex]['fields'][$fieldIndex];
                $template = $this->templateFields[$name]['component'] ?? null;

                if (($field['type'] ?? null) !== ($current['type'] ?? null)) {
                    $this->fail("Field '{$name}' cannot change type.");
                }

                $this->checkProperties($current, $field, $template, ['fields'], "field '{$name}'");

                if (array_key_exists('fields', $field)) {
                    if (FormTemplateComponentLocks::flags($current, $template, $this->settings, false)['__properties_locked_by_template']) {
                        if (($current['fields'] ?? null) !== $field['fields']) {
                            $this->fail("Properties of field '{$name}' are locked by the template.");
                        }
                    } else {
                        $field['fields'] = $this->mergeColumns($current['fields'] ?? [], $field['fields'], $template['fields'] ?? []);
                    }
                }

                $rows[$rowIndex]['fields'][$fieldIndex] = array_replace($current, $field);
                $targetRows[$rowIndex] = true;
            }

            if ($newFields !== []) {
                if (count($targetRows) === 1) {
                    $rowIndex = array_key_first($targetRows);

                    if (!empty($patch['__api_smart_row'])) {
                        $rows = $this->appendSmartFields($rows, $rowIndex, $newFields);
                    } else {
                        array_push($rows[$rowIndex]['fields'], ...$newFields);
                    }
                } else {
                    $rows[] = ['fields' => $newFields];
                }
            }
        }

        return $rows;
    }

    /**
     * Adds shortcut fields without overfilling a row containing existing fields.
     *
     * @param array $rows The existing rows.
     * @param int $rowIndex The row containing the matched fields.
     * @param array $fields The new fields to append.
     * @return array The rows with new fields placed using the form's automatic layout.
     */
    private function appendSmartFields(array $rows, int $rowIndex, array $fields): array {
        if ($this->provider === null) {
            throw new \LogicException('A component provider is required for automatic form row layout.');
        }

        $existing = array_map(fn (array $field): array => ['type' => $field['type'], 'name' => $field['name']], $rows[$rowIndex]['fields']);

        $form = FormComponent::__make($this->provider, function (FormComponent $form) use ($existing, $fields): void {
            $form->row(['fields' => $existing]);

            foreach ($fields as $field) {
                $form->field($field['type'], ['name' => $field['name']]);
            }
        });

        $offset = 0;

        foreach ($form->getRows() as $index => $row) {
            $count = count($row->getFields()) - ($index === 0 ? count($existing) : 0);

            if ($count <= 0) {
                continue;
            }

            $added = array_slice($fields, $offset, $count);

            if ($index === 0) {
                array_push($rows[$rowIndex]['fields'], ...$added);
            } else {
                $rows[] = ['fields' => $added];
            }

            $offset += $count;
        }

        return $rows;
    }

    /**
     * Merges repeater columns by name, retaining omitted columns and enforcing locks.
     *
     * @param array $current The existing columns.
     * @param array $patches The submitted columns.
     * @param array $template The template columns.
     * @return array
     */
    private function mergeColumns(array $current, array $patches, array $template): array {
        $seen = [];

        foreach ($patches as $column) {
            $name = $column['name'];

            if (isset($seen[$name])) {
                $this->fail("Repeater column '{$name}' occurs more than once.");
            }

            $seen[$name] = true;
            $index = array_search($name, array_column($current, 'name'), true);

            if ($index === false) {
                $this->ensureAddAllowed();
                $current[] = $column;
                continue;
            }

            $original = $current[$index];

            if (($column['type'] ?? null) !== ($original['type'] ?? null)) {
                $this->fail("Repeater column '{$name}' cannot change type.");
            }

            $templateIndex = array_search($name, array_column($template, 'name'), true);
            $templateColumn = $templateIndex === false ? null : $template[$templateIndex];
            $this->checkProperties($original, $column, $templateColumn, ['fields'], "repeater column '{$name}'");

            if (array_key_exists('fields', $column)) {
                if (FormTemplateComponentLocks::flags($original, $templateColumn, $this->settings, false)['__properties_locked_by_template']) {
                    if (($original['fields'] ?? null) !== $column['fields']) {
                        $this->fail("Properties of repeater column '{$name}' are locked by the template.");
                    }
                } else {
                    $column['fields'] = $this->mergeColumns($original['fields'] ?? [], $column['fields'], $templateColumn['fields'] ?? []);
                }
            }

            $current[$index] = array_replace($original, $column);
        }

        return $current;
    }

    /**
     * Rejects attempts to override protected template component properties or lock flags.
     *
     * @param array $current The existing component.
     * @param array $patch The submitted properties.
     * @param array|null $template The original template component, if any.
     * @param array $ignored Child keys handled separately.
     * @param string $label The component description.
     * @return void
     */
    private function checkProperties(array $current, array $patch, ?array $template, array $ignored, string $label): void {
        $flags = FormTemplateComponentLocks::flags($current, $template, $this->settings, false);

        foreach ($patch as $name => $value) {
            if (in_array($name, $ignored, true)) {
                continue;
            }

            $protected = isset(FormTemplateComponentLocks::SETTINGS[$name]) || $name === '__is_locked_by_template'
                || $flags['__properties_locked_by_template'];

            if ($protected && (!array_key_exists($name, $current) || $current[$name] !== $value)) {
                $this->fail("Properties of {$label} are locked by the template.");
            }
        }
    }

    /**
     * Rejects new components when the selected template disallows them.
     *
     * @return void
     */
    private function ensureAddAllowed(): void {
        if (!filter_var($this->settings['allow_add_components'] ?? true, FILTER_VALIDATE_BOOLEAN)) {
            $this->fail('The template does not allow new form components.');
        }
    }

    /**
     * Returns a structured form-structure validation error.
     *
     * @param string $message The validation failure.
     * @return never
     */
    private function fail(string $message): never {
        throw ValidationException::withMessages(['form_structure' => [$message]]);
    }
}
