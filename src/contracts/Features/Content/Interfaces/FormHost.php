<?php

namespace MM\Meros\Contracts\Features\Content\Interfaces;

use Closure;

use MM\Meros\App\Models\Post;
use MM\Meros\Contracts\Providers\FeatureProvider;

use MM\Meros\Contracts\Features\Components\Form as FormComponent;
use MM\Meros\Contracts\Features\Components\Field;

use MM\Meros\App\Models\FormTemplate;

interface FormHost {
    public function getProvider(): FeatureProvider;
    public function getHandle(string $format = 'default'): string;
    public function getFormStructure(?int $postId = null, bool $refresh = false): array;
    public function getFormActions(?int $postId = null, bool $refresh = false): array;

    /**
     * Converts normalized actions into the actions editor's storage representation.
     *
     * @param array $actions The normalized configurations.
     * @param int $postId The owning post ID.
     * @return array
     */
    public function getFormActionsStorageValue(array $actions, int $postId): array;

    public function getFormSettings(?int $postId = null, bool $refresh = false): array;
    public function getFormInstance(Post|int $post, array $rows = [], array $availableFields = [], bool $hideSubmitButton = false): FormComponent;
    public function getFormTemplateTitle(?int $postId = null): string;
    public function getFormTemplateDescription(?int $postId = null): string;
    public function getFormTemplateSettings(bool $refresh = false, ?int $postId = null): array;
    /**
     * Returns the selected template's serialized structure.
     *
     * @param bool $refresh Whether to refresh cached metadata.
     * @param int|null $postId The post using the template.
     * @return array
     */
    public function getFormTemplateStructure(bool $refresh = false, ?int $postId = null): array;
    public function getFormTemplateActions(bool $refresh = false, ?int $postId = null): array;
    public function areFormActionsLocked(?int $postId = null): bool;
    public function getTemplateFields(?int $postId = null): ?array;
    public function hasComponentFormTemplate(?int $postId = null): bool;
    public function hasConfigurableFormTemplate(?int $postId = null): bool;
    public function hasFormTemplate(?int $postId = null): bool;
    public function getFormTemplate(string $type = 'default', ?int $postId = null): FormTemplate|FormComponent|null;
    public function getDeclaredFormTemplateNames(): array;
    public function getAvailableFormTemplates(): array;
    public function getSelectedFormTemplateKey(?int $postId = null): ?string;
    public function selectFormTemplate(int $postId, string $key): bool;
    public function hasStoredFormData(int $postId): bool;
    public function resetForm(int $postId): void;
    public function getFormStructureMetaKey(): string;
    public function handleSubmission(int $id, array|string $data): array;
    public function findField(Post $post, string $name, string $originalName, ?string $fieldClass = null): ?Field;
    public function getStoredFields(int $postId, array $config = []): ?array;
    public function metaBox(string $id, string $title, Closure $callback, string $context = 'advanced', string $priority = 'default'): void;

    /**
     * Inspects the form host and its metadata.
     *
     * @param int|null $id The post ID.
     * @param bool $refresh Whether to refresh cached metadata.
     * @param bool $excludeSensitive Whether to exclude metadata hidden from the Meros API.
     * @return array
     */
    public function inspect(?int $id = null, bool $refresh = false, bool $excludeSensitive = false): array;
}