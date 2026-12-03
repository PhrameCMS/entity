<?php

declare(strict_types=1);

namespace PhrameCms\Entity\Field\Type;

use PhrameCms\Core\Schema\ValidationError;
use PhrameCms\Core\Schema\ValidationResult;
use PhrameCms\Entity\Exception\EntityException;
use PhrameCms\Entity\Schema\FieldInstanceDefinition;
use PhrameCms\Entity\Schema\FieldStorageDefinition;

final readonly class UrlFieldType extends AbstractFieldType
{
    /** @var list<string> */
    public const array DEFAULT_ALLOWED_SCHEMES = ['http', 'https'];

    /** @var list<string> */
    public const array DANGEROUS_SCHEMES = ['javascript', 'data', 'vbscript', 'file'];

    private const string SCHEME_REGEX = '/\A[a-z][a-z0-9+.-]*\z/';

    private const string CONTROL_OR_WHITESPACE_REGEX = '/[\x00-\x1F\x7F\s]/u';

    public function type(): string
    {
        return 'url';
    }

    public function jsonSchema(FieldStorageDefinition $storage, FieldInstanceDefinition $instance): array
    {
        $this->resolveAllowedSchemes($storage);

        $minLength = $this->resolveNonNegativeInt('minLength', $storage, $instance);
        $maxLength = $this->resolveNonNegativeInt('maxLength', $storage, $instance);

        if ($minLength !== null && $maxLength !== null && $minLength > $maxLength) {
            throw new EntityException(sprintf(
                'Constraint "minLength" (%d) cannot exceed "maxLength" (%d) on field "%s.%s".',
                $minLength,
                $maxLength,
                $storage->entityType,
                $storage->name,
            ));
        }

        $schema = [
            'type' => 'string',
            'format' => 'uri',
        ];

        if ($minLength !== null) {
            $schema['minLength'] = $minLength;
        }

        if ($maxLength !== null) {
            $schema['maxLength'] = $maxLength;
        }

        return $schema;
    }

    public function validate(
        mixed $value,
        FieldStorageDefinition $storage,
        FieldInstanceDefinition $instance,
    ): ValidationResult {
        $schemaResult = parent::validate($value, $storage, $instance);

        if (!$schemaResult->isValid()) {
            return $schemaResult;
        }

        $allowedSchemes = $this->resolveAllowedSchemes($storage);
        $errorMessage = is_string($value)
            ? self::validateUrlString($value, $allowedSchemes)
            : 'Value must be a valid URL.';

        if ($errorMessage !== null) {
            return ValidationResult::invalid([
                new ValidationError(
                    path: '/' . $instance->fieldName,
                    message: $errorMessage,
                    keyword: 'format',
                ),
            ]);
        }

        return ValidationResult::valid();
    }

    public function normalize(mixed $value, FieldStorageDefinition $storage): ?string
    {
        $allowedSchemes = $this->resolveAllowedSchemes($storage);

        if ($value === null) {
            return null;
        }

        if (!is_string($value) || self::validateUrlString($value, $allowedSchemes) !== null) {
            throw $this->invalidValueException($storage, 'a valid URL or null', $value);
        }

        return $value;
    }

    public function denormalize(mixed $value, FieldStorageDefinition $storage): ?string
    {
        return $this->normalize($value, $storage);
    }

    /**
     * @return list<string>
     *
     * @throws EntityException
     */
    private function resolveAllowedSchemes(FieldStorageDefinition $storage): array
    {
        if (!array_key_exists('allowed_schemes', $storage->settings)) {
            return self::DEFAULT_ALLOWED_SCHEMES;
        }

        $raw = $storage->settings['allowed_schemes'];

        if (!is_array($raw) || $raw === [] || !array_is_list($raw)) {
            throw new EntityException(sprintf(
                'Setting "allowed_schemes" on URL field "%s.%s" must be a non-empty list of lowercase RFC 3986 schemes.',
                $storage->entityType,
                $storage->name,
            ));
        }

        $schemes = [];
        foreach ($raw as $scheme) {
            if (!is_string($scheme) || preg_match(self::SCHEME_REGEX, $scheme) !== 1) {
                throw new EntityException(sprintf(
                    'Invalid scheme "%s" in "allowed_schemes" on URL field "%s.%s": must be a lowercase RFC 3986 scheme.',
                    is_string($scheme) ? $scheme : get_debug_type($scheme),
                    $storage->entityType,
                    $storage->name,
                ));
            }

            if (in_array($scheme, self::DANGEROUS_SCHEMES, true)) {
                throw new EntityException(sprintf(
                    'Dangerous scheme "%s" is not permitted in "allowed_schemes" on URL field "%s.%s".',
                    $scheme,
                    $storage->entityType,
                    $storage->name,
                ));
            }

            $schemes[] = $scheme;
        }

        return array_values(array_unique($schemes));
    }

    /**
     * @param list<string> $allowedSchemes
     */
    private static function validateUrlString(string $value, array $allowedSchemes): ?string
    {
        if (preg_match(self::CONTROL_OR_WHITESPACE_REGEX, $value) !== 0) {
            return 'URL must not contain control characters or whitespace.';
        }

        if (filter_var($value, FILTER_VALIDATE_URL) === false) {
            return 'Value must be a valid URL.';
        }

        $scheme = parse_url($value, PHP_URL_SCHEME);
        if (!is_string($scheme)) {
            return 'Value must be a valid URL.';
        }

        $normalizedScheme = strtolower($scheme);
        if (!in_array($normalizedScheme, $allowedSchemes, true)) {
            return sprintf(
                'URL scheme "%s" is not allowed; permitted schemes: %s.',
                $normalizedScheme,
                implode(', ', $allowedSchemes),
            );
        }

        return null;
    }
}
