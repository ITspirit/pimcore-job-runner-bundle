<?php

declare(strict_types=1);

namespace Itspirit\JobRunnerBundle\Attribute;

/**
 * Refines an argument or option of a console command for the start form
 * (on the command class, one per parameter):
 *
 *     #[JobParameter('class', type: JobParameter::CLASS_NAME, label: 'Class')]
 *     #[JobParameter('folder', type: JobParameter::FOLDER, elementType: 'asset')]
 *     #[JobParameter('mode', type: JobParameter::SELECT, options: ['full' => 'Full', 'delta' => 'Changes only'])]
 *
 * On job classes (ADR-0008) the attributes are the parameters themselves:
 * then $multiple, $default and $description apply, and type "bool" gives a
 * checkbox.
 *
 * Types and what the command gets: text (as typed), select (one of options /
 * of the provider's options - value), number, date (Y-m-d), element (id),
 * folder (path), class (class name), language (code), file (path of the
 * uploaded file, readable for the run).
 */
#[\Attribute(\Attribute::TARGET_CLASS | \Attribute::IS_REPEATABLE)]
final readonly class JobParameter
{
    public const string TEXT = 'text';
    public const string SELECT = 'select';
    public const string NUMBER = 'number';
    public const string DATE = 'date';
    public const string ELEMENT = 'element';
    public const string FOLDER = 'folder';
    public const string CLASS_NAME = 'class';
    public const string LANGUAGE = 'language';
    public const string FILE = 'file';
    public const string BOOL = 'bool';

    /**
     * @param string                              $name        argument or option name
     * @param array<int|string, string>|list<string> $options  select: value => label (or a list of values)
     * @param class-string<ParameterOptions>|null $provider    select: service giving the options instead
     * @param 'object'|'asset'|'document'         $elementType element/folder: kind of element
     * @param list<string>                        $classes     element: allowed data object classes (empty = all)
     * @param bool|null                           $required    overrides the command's definition
     * @param string|null                         $pattern     text: regular expression the value must match (without delimiters)
     * @param bool                                $multiple    job classes: several values (a list)
     * @param mixed                               $default     job classes: default value
     * @param list<string>                        $fileTypes   file: allowed file name extensions, e.g. ['csv', 'xlsx'] (empty = any)
     */
    public function __construct(
        public string $name,
        public string $type = self::TEXT,
        public ?string $label = null,
        public array $options = [],
        public ?string $provider = null,
        public string $elementType = 'object',
        public array $classes = [],
        public ?bool $required = null,
        public ?string $pattern = null,
        public int|float|null $min = null,
        public int|float|null $max = null,
        public bool $multiple = false,
        public mixed $default = null,
        public string $description = '',
        public array $fileTypes = [],
    ) {
    }
}
