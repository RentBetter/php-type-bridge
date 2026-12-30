<?php

declare(strict_types=1);

namespace PTGS\TypeBridge\Support;

use Closure;
use PTGS\TypeBridge\Contract\ContractFormType;
use PTGS\TypeBridge\Contract\ProvidesContractOptions;
use PTGS\TypeBridge\Model\CollectedFormField;
use PTGS\TypeBridge\Model\FailedBlank;
use ReflectionAttribute;
use ReflectionProperty;
use RuntimeException;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Form\ChoiceList\ChoiceListInterface;
use Symfony\Component\Form\Exception\ExceptionInterface as FormException;
use Symfony\Component\Form\Exception\TransformationFailedException;
use Symfony\Component\Form\Extension\Core\CoreExtension;
use Symfony\Component\Form\Extension\Core\EventListener\ResizeFormListener;
use Symfony\Component\Form\Extension\Core\EventListener\TrimListener;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\CollectionType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\Extension\Validator\ValidatorExtension;
use Symfony\Component\Form\Form;
use Symfony\Component\Form\FormConfigBuilder;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormConfigInterface;
use Symfony\Component\Form\FormEvents;
use Symfony\Component\Form\FormFactory;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormRegistry;
use Symfony\Component\Form\FormRegistryInterface;
use Symfony\Component\Form\FormTypeInterface;
use Symfony\Component\Form\ResolvedFormTypeFactory;
use Symfony\Component\OptionsResolver\Exception\ExceptionInterface as OptionsException;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\Constraints\All;
use Symfony\Component\Validator\Constraints\Choice;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Constraints\NotNull;
use Symfony\Component\Validator\Constraints\Valid;
use Symfony\Component\Validator\Mapping\CascadingStrategy;
use Symfony\Component\Validator\Mapping\ClassMetadataInterface;
use Symfony\Component\Validator\Mapping\PropertyMetadataInterface;
use Symfony\Component\Validator\Validation;
use Symfony\Component\Validator\Validator\ValidatorInterface;
use Throwable;

final class FormTypeInspector
{
    private FormFactoryInterface $formFactory;

    /** The types the inspection factory knows, where it built that factory itself; null for one given it. */
    private ?FormRegistryInterface $registry = null;

    /** Reads a class's validation metadata, for whether a property cascades ({@see self::cascades()}). */
    private ?ValidatorInterface $validatorMetadata = null;

    /**
     * A form not required, to hold one whose `empty_data` is run where a form holding it isn't
     * required ({@see self::blankValue()}).
     *
     * @var Form<mixed>|null
     */
    private ?Form $notRequired = null;

    /** @var array<string, array{dataClass: ?class-string, fields: list<CollectedFormField>, key: string}> by form class, and whether its blanks are asked: each built and read once, however many endpoints take it */
    private array $inspected = [];

    /**
     * The forms being read, by how each is built ({@see self::key()}), from the one inspected down to
     * the field being read: a collection whose entries are built as one of them nests it, and is
     * marked so rather than read again.
     *
     * @var array<string, true>
     */
    private array $reading = [];

    public function __construct(?FormFactoryInterface $formFactory = null)
    {
        // The validator extension makes form-level validation options (constraints,
        // validation_groups, …) valid when a form is built for inspection — consuming apps
        // routinely attach field constraints. No validation is ever run here; the form is
        // built only to read its field structure.
        if (null === $formFactory) {
            $this->registry = new FormRegistry([new CoreExtension(), new ValidatorExtension(Validation::createValidator())], new ResolvedFormTypeFactory());
            $formFactory = new FormFactory($this->registry);
        }
        $this->formFactory = $formFactory;
    }

    /**
     * @param class-string $formClass
     * @param bool         $blanks    whether each field's blank is read ({@see CollectedFormField::$blankValue}):
     *                                its `empty_data`, application code, is run for it, which only an MCP
     *                                tool's schema needs — null otherwise
     * @return array{dataClass: ?class-string, fields: list<CollectedFormField>, key: string}
     */
    public function inspect(string $formClass, bool $blanks = false): array
    {
        // One read with the blanks has all one without them has.
        if (!$blanks && isset($this->inspected[$formClass . "\0blanks"])) {
            return $this->inspected[$formClass . "\0blanks"];
        }

        return $this->inspected[$formClass . ($blanks ? "\0blanks" : '')] ??= $this->inspectAnew($formClass, $blanks);
    }

    /**
     * @param class-string $formClass
     * @return array{dataClass: ?class-string, fields: list<CollectedFormField>, key: string}
     */
    private function inspectAnew(string $formClass, bool $blanks): array
    {
        if (!class_exists($formClass)) {
            throw new RuntimeException(\sprintf('Form class "%s" was not found.', $formClass));
        }

        $this->assertFormTypeInterface($formClass);
        $this->assertContractFormType($formClass);

        try {
            $options = is_a($formClass, ProvidesContractOptions::class, true) ? $formClass::contractOptions() : [];
            $builder = $this->formFactory->createBuilder($formClass, options: $options);
        } catch (OptionsException|FormException $exception) {
            // A form built here gets only the options it provides for it, so one that requires
            // another — a `project` to scope its entity choices, say — cannot be inspected. That is
            // a fact about the form worth reporting as such, not an analysis crash: a
            // RuntimeException is what the validator turns into a finding and the collector into a
            // generation error.
            throw new RuntimeException(\sprintf(
                'Form "%s" cannot be built for inspection: %s Give the option a default, provide it with ProvidesContractOptions, or keep the form off the contract surface.',
                $formClass,
                $exception->getMessage(),
            ), previous: $exception);
        }

        /** @var class-string|null $dataClass */
        $dataClass = $builder->getOption('data_class');

        $key = self::key($builder);
        $this->reading = [$key => true];
        try {
            $fields = $this->collectFields($builder, self::rewritesChildren($builder->getFormConfig()), validated: true, blanks: $blanks, required: $builder->getFormConfig()->getRequired());
        } catch (OptionsException|FormException $exception) {
            // The same fact about a form it holds, which Symfony builds only as its fields are read
            throw new RuntimeException(\sprintf(
                'A field of form "%s" cannot be built for inspection: %s Give the option a default, or pass it where the field is added.',
                $formClass,
                $exception->getMessage(),
            ), previous: $exception);
        } finally {
            $this->reading = [];
        }

        return ['dataClass' => $dataClass, 'fields' => $fields, 'key' => $key];
    }

    /**
     * @param FormBuilderInterface<mixed> $builder
     * @param bool                        $rewritten whether a listener of the form or of one holding it may
     *                                               rewrite what its fields are sent ({@see self::rewritesChildren()})
     * @param bool                        $validated whether the object the form's data is gets its own constraints
     *                                               validated: Symfony validates the root's data, and an embedded
     *                                               object only where its property cascades (#[Assert\Valid]) — a
     *                                               field's own `constraints` option holds wherever it is submitted
     * @param bool                        $required  whether the form is required as Symfony's Form::isRequired()
     *                                               reads it: it and every form holding it — one that isn't makes
     *                                               none it holds required, whatever their own `required` says
     *
     * @return list<CollectedFormField>
     */
    private function collectFields(FormBuilderInterface $builder, bool $rewritten, bool $validated, bool $blanks, bool $required): array
    {
        $fields = [];
        $ownerClass = $builder->getFormConfig()->getDataClass();

        foreach ($builder->all() as $name => $child) {
            $config = $child->getFormConfig();
            $formTypeClass = $config->getType()->getInnerType()::class;
            if (!$this->isFrameworkFormType($formTypeClass) && $this->requiresContractMarker($config)) {
                $this->assertContractFormType($formTypeClass);
            }

            $name = (string) $name;
            $propertyPath = $this->resolvePropertyPath($config, $name);
            $property = $config->getMapped() ? $this->boundProperty($ownerClass, $propertyPath) : null;
            $own = $this->ownConstraints($config);
            $formConstraints = $this->collectConstraints($own, null);
            $constraints = $validated ? $this->collectConstraints($own, $property) : $formConstraints;
            $heldConstraints = $validated && null !== $property ? array_values(array_filter($this->propertyConstraints($property), HeldConstraints::validatedByDefault(...))) : [];
            // What it holds is validated in turn where it cascades: a Valid among its own
            // `constraints`, which hold wherever it is submitted; or, from a validated object, one on
            // its property, or its class's #[Assert\Cascade].
            $cascades = self::holdsValid($formConstraints) || ($validated && (self::holdsValid($constraints)
                || (null !== $property && null !== $ownerClass && $this->cascades($ownerClass, $property->getName()))));
            $entry = $this->entryBuilder($config);
            $entryOwn = null === $entry ? [] : $this->collectConstraints($this->ownConstraints($entry->getFormConfig()), null);
            $fieldRequired = $required && $config->getRequired();
            // A collection whose entries are built as a form being read above it — its type, with its
            // options — nests that form: a step's steps. Symfony builds such a collection's entries
            // only as deep as what is sent goes; read, its fields would be read forever. They are the
            // form's being read already. One built with other options (a comment's replies, built
            // with none of their own) is another form, read as it is built.
            $key = $config->getCompound() ? self::key($child) : null;
            $entryKey = null === $entry ? null : self::key($entry);
            $entryRecurses = null !== $entryKey && isset($this->reading[$entryKey]);

            $fields[] = new CollectedFormField(
                name: $name,
                formTypeClass: $formTypeClass,
                required: $fieldRequired,
                mapped: $config->getMapped(),
                compound: $config->getCompound(),
                dataClass: $config->getDataClass(),
                propertyPath: $propertyPath,
                entryTypeClass: $this->resolveEntryTypeClass($config),
                entryDataClass: self::entryDataClass($entry),
                enumClass: $this->resolveStringOption($config, 'class'),
                input: $this->resolveStringOption($config, 'input'),
                multiple: $this->isMultipleChoice($config),
                hasModelTransformers: [] !== $config->getModelTransformers(),
                hasViewTransformers: [] !== $config->getViewTransformers(),
                // An expanded choice draws its choices as buttons, children named 0, 1, …: it reads
                // what is sent itself, and none of them is a field a request sends — as a field, or
                // as each entry of a collection.
                children: self::isOfType($config, ChoiceType::class) || null === $key ? [] : $this->reading($key, fn (): array => $this->collectFields($child, $rewritten || self::rewritesChildren($config), $cascades, $blanks, $fieldRequired)),
                entryChildren: null !== $entry && null !== $entryKey && !$entryRecurses && $entry->getCompound() && !self::isOfType($entry->getFormConfig(), ChoiceType::class) ? $this->reading($entryKey, fn (): array => $this->collectFields(
                    $entry,
                    $rewritten || self::rewritesChildren($config) || self::rewritesChildren($entry->getFormConfig()),
                    $cascades || self::holdsValid($entryOwn),
                    $blanks,
                    $fieldRequired && $entry->getFormConfig()->getRequired(),
                )) : [],
                choiceValues: $this->resolveChoiceValues($config, $constraints),
                constraints: $constraints,
                ownerClass: $property?->getDeclaringClass()->getName(),
                trim: false !== $this->resolveOption($config, 'trim'),
                blankValue: $blanks ? $this->blankValue($config, self::mappedFieldNames($child), $required) : null,
                entryConstraints: self::entryConstraints($entryOwn, $constraints),
                entryBlankValue: null === $entry || !$blanks ? null : $this->blankValue($entry->getFormConfig(), self::mappedFieldNames($entry), $fieldRequired),
                transformsValue: $rewritten || self::transformsValue($config),
                formConstraints: $formConstraints,
                heldConstraints: $heldConstraints,
                initialValue: self::initialValue($property),
                refusedMissing: self::refusedMissing($own),
                entryCompound: null !== $entry && $entry->getCompound(),
                entryTransformsValue: null !== $entry && ($rewritten || self::rewritesChildren($config) || self::transformsValue($entry->getFormConfig())),
                entryRecurses: $entryRecurses,
                key: $key,
                entryKey: $entryKey,
            );
        }

        return $fields;
    }

    /**
     * How a form is built: its type and its options as resolved — two forms with one key take the same
     * fields. A closure among the options is where it is written, built afresh each time the form is;
     * an object its class and what it holds, read a few levels down. `block_name`, which a collection
     * sets on every entry, names the block a theme renders it with, and is left out.
     *
     * @param FormBuilderInterface<mixed> $builder
     */
    public static function key(FormBuilderInterface $builder): string
    {
        $config = $builder->getFormConfig();
        $options = $config->getOptions();
        unset($options['block_name']);

        return $config->getType()->getInnerType()::class . "\0" . md5(serialize(self::fingerprint($options)));
    }

    private static function fingerprint(mixed $value, int $depth = 0): mixed
    {
        if ($value instanceof \Closure) {
            $function = new \ReflectionFunction($value);

            return 'closure ' . $function->getFileName() . ':' . $function->getStartLine();
        }
        if (\is_array($value)) {
            return $depth > 4 ? 'array' : array_map(static fn (mixed $item): mixed => self::fingerprint($item, $depth + 1), $value);
        }
        if (\is_object($value)) {
            return [$value::class => $depth > 4 ? null : self::fingerprint((array) $value, $depth + 1)];
        }

        return \is_resource($value) ? 'resource' : $value;
    }

    /**
     * What `$read` reads of a form, with the form ({@see self::key()}) among those being read while it does.
     *
     * @template T
     *
     * @param \Closure(): T $read
     *
     * @return T
     */
    private function reading(string $key, \Closure $read): mixed
    {
        $outer = $this->reading;
        $this->reading[$key] = true;
        try {
            return $read();
        } finally {
            $this->reading = $outer;
        }
    }

    /**
     * What a new object of the data class holds at the property: its default, or a promoted one's
     * from the constructor; null where it declares none, as the validator reads a property never set.
     */
    private static function initialValue(?ReflectionProperty $property): mixed
    {
        if (null === $property) {
            return null;
        }
        if ($property->hasDefaultValue()) {
            return $property->getDefaultValue();
        }
        if ($property->isPromoted()) {
            foreach ($property->getDeclaringClass()->getConstructor()?->getParameters() ?? [] as $parameter) {
                if ($parameter->getName() === $property->getName() && $parameter->isDefaultValueAvailable()) {
                    return $parameter->getDefaultValue();
                }
            }
        }

        return null;
    }

    /**
     * What a field reaches validation as when it is left out of a request, sent as null or sent
     * blank: Symfony submits it null, and its form makes of that what Form::submit() does — its
     * `empty_data`, through its view transformers and then its model ones, '' read as null where it
     * has no view transformer. So a text field is null, or '' where TextType keeps an `empty_data` of
     * '' a string, or `'n/a'` where that is its `empty_data`; a number is null, or 0 from an
     * `empty_data` of '0'; a checkbox is left unticked, false; a choice is none, a multiple one [].
     * Listeners, which see only what was sent, are not run.
     *
     * A compound field is what its type makes it: a collection is emptied, []; an expanded choice
     * chooses none; an embedded form is a new object of its data class where it is required, null
     * where it isn't — nor the form holding it, nor any holding that, as Form::isRequired() reads
     * it — and with no data class the array its fields are written into, each blank. A
     * choice a loader fills is never loaded here. One whose transformer fails a blank is a
     * {@see FailedBlank}: the form is invalid, as Symfony submits it.
     *
     * @param FormConfigInterface<mixed> $config
     * @param list<string>               $fieldNames the fields an embedded form writes into its data
     * @param bool                       $held       whether the form holding the field is required, and every
     *                                               one holding that
     */
    private function blankValue(FormConfigInterface $config, array $fieldNames, bool $held): mixed
    {
        if ($config->getCompound()) {
            if (self::isOfType($config, CollectionType::class) || $this->isMultipleChoice($config)) {
                return [];
            }
        } elseif (null !== $this->resolveOption($config, 'choice_loader')) {
            return $this->isMultipleChoice($config) ? [] : null;
        }

        try {
            $value = $config->getEmptyData();
            if ($value instanceof Closure) {
                $form = new Form($config);
                if (!$held) {
                    // Form::isRequired() asks the form holding it first: one not required, no form it
                    // holds is.
                    $form->setParent($this->notRequired ??= new Form((new FormConfigBuilder('holder', null, new EventDispatcher()))->setRequired(false)));
                }
                $value = $value($form, null);
            }
            // An embedded form with no data class is the array its fields are written into, each
            // blank; one with a data class is what its `empty_data` makes — a new object of the class
            // where the form is required, null where it isn't.
            if ($config->getCompound() && null === $config->getDataClass() && [] === $value) {
                $value = array_fill_keys($fieldNames, null);
            }
            $viewTransformers = $config->getViewTransformers();
            if ([] === $viewTransformers && '' === $value) {
                $value = null;
            }
            foreach ([...array_reverse($viewTransformers), ...array_reverse($config->getModelTransformers())] as $transformer) {
                $value = $transformer->reverseTransform($value);
            }

            return $value;
        } catch (TransformationFailedException) {
            return new FailedBlank();
        } catch (Throwable) {
            // An `empty_data` closure that reads what only a request has: what it makes is unknown.
            return null;
        }
    }

    /**
     * Whether the constraints, as always held, cascade into what they validate: a Valid among them.
     *
     * @param list<Constraint> $constraints
     */
    private static function holdsValid(array $constraints): bool
    {
        return array_any(HeldConstraints::always($constraints), static fn (Constraint $constraint): bool => $constraint instanceof Valid);
    }

    /**
     * Whether the validator cascades into what the class's property holds, as its metadata says:
     * a #[Assert\Valid] on the property, or the class's #[Assert\Cascade], which cascades into
     * every property it holds an object or an array in.
     */
    private function cascades(string $class, string $property): bool
    {
        try {
            $metadata = ($this->validatorMetadata ??= Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator())->getMetadataFor($class);
        } catch (Throwable) {
            return false;
        }

        return $metadata instanceof ClassMetadataInterface
            && array_any($metadata->getPropertyMetadata($property), static fn (PropertyMetadataInterface $member): bool => CascadingStrategy::CASCADE === $member->getCascadingStrategy());
    }

    /**
     * The names of the fields a form writes into its data.
     *
     * @param FormBuilderInterface<mixed> $form
     *
     * @return list<string>
     */
    private static function mappedFieldNames(FormBuilderInterface $form): array
    {
        $names = [];
        foreach ($form->all() as $name => $field) {
            if ($field->getMapped()) {
                $names[] = (string) $name;
            }
        }

        return $names;
    }

    /**
     * Whether the form changes a submitted value before it is validated: a model transformer does, and
     * a view transformer — a number's, a date's, a choice's — but TextType's own, which turns only a
     * null into ''. So does a listener that rewrites what was sent before it is read (PRE_SUBMIT) or
     * once it is (SUBMIT): UrlType's adding a default protocol, a project's own. Symfony's trimming is
     * the `trim` option's to say.
     *
     * @param FormConfigInterface<mixed> $config
     */
    private static function transformsValue(FormConfigInterface $config): bool
    {
        if ([] !== $config->getModelTransformers()) {
            return true;
        }
        foreach ($config->getViewTransformers() as $transformer) {
            if (!$transformer instanceof TextType) {
                return true;
            }
        }
        return self::rewritesOnSubmit($config, TrimListener::class);
    }

    /**
     * Whether a listener of a compound form may rewrite what its fields are sent before they are
     * validated: one that reads the form's submitted data before its fields do (PRE_SUBMIT) or its
     * data once they have (SUBMIT) — which fields it touches it doesn't say. A collection's resizing,
     * which adds and removes entries but rewrites none, and Symfony's trimming do not.
     *
     * A type extension the application registers is not loaded here, and what its listeners do is
     * not seen.
     *
     * @param FormConfigInterface<mixed> $config
     */
    private static function rewritesChildren(FormConfigInterface $config): bool
    {
        return self::rewritesOnSubmit($config, TrimListener::class, ResizeFormListener::class);
    }

    /**
     * Whether a listener reads what is submitted before it is read (PRE_SUBMIT) or once it is
     * (SUBMIT), and may rewrite it: any but those known to rewrite nothing that is validated.
     *
     * @param FormConfigInterface<mixed> $config
     * @param class-string              ...$harmless the listeners known not to
     */
    private static function rewritesOnSubmit(FormConfigInterface $config, string ...$harmless): bool
    {
        foreach ([FormEvents::PRE_SUBMIT, FormEvents::SUBMIT] as $event) {
            foreach ($config->getEventDispatcher()->getListeners($event) as $listener) {
                if (!\is_array($listener) || !array_any($harmless, static fn (string $class): bool => $listener[0] instanceof $class)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * What each entry of a collection is held to: the constraints its entry type gives it — its own
     * and its `entry_options`', resolved as the collection builds each entry — and those an All the
     * collection is always held to applies to every entry, Default group alone in both.
     *
     * @param list<Constraint> $entryOwn    the entry's own, as the collection builds each entry
     * @param list<Constraint> $constraints the collection field's own
     *
     * @return list<Constraint>
     */
    private static function entryConstraints(array $entryOwn, array $constraints): array
    {
        $held = $entryOwn;
        foreach (HeldConstraints::always($constraints) as $constraint) {
            if ($constraint instanceof All) {
                $held = [...$held, ...HeldConstraints::eachOf($constraint)];
            }
        }

        return $held;
    }

    /**
     * The values a choice field accepts, as its built form reads a submitted one: the values of
     * its choice list. They are what a request sends whatever the choices themselves are — an
     * enum's backing value under Symfony's EnumType, whatever `choice_value` reads off each
     * choice where a type sets it (an id, say), the choices themselves in a plain list — so
     * reading them here answers every type in the choice family the same way, its own included.
     *
     * An `Assert\Choice` with explicit `choices` narrows them — one the field is always held to,
     * beside its others or in a Sequentially or a Compound ({@see HeldConstraints::always()}). Its
     * choices are model data, an enum case rather than its id, so they become values through the
     * same choice list; with `match: false` they are the ones refused instead.
     *
     * Null for a field with no choice list, and for one that loads its choices: a loader may
     * query (EntityType's does), and inspection never runs one.
     *
     * @param FormConfigInterface<mixed> $config
     * @param list<Constraint>           $constraints
     *
     * @return list<string>|null
     */
    private function resolveChoiceValues(FormConfigInterface $config, array $constraints): ?array
    {
        if (!$config->hasAttribute('choice_list') || null !== $this->resolveOption($config, 'choice_loader')) {
            return null;
        }

        $choiceList = $config->getAttribute('choice_list');
        if (!$choiceList instanceof ChoiceListInterface) {
            return null;
        }

        $values = $choiceList->getValues();
        foreach (HeldConstraints::always($constraints) as $constraint) {
            if (!$constraint instanceof Choice || null === $constraint->choices) {
                continue;
            }

            $named = $choiceList->getValuesForChoices($constraint->choices);
            $values = $constraint->match ? array_intersect($values, $named) : array_diff($values, $named);
        }

        return array_values($values);
    }

    /**
     * The field's own `constraints` option, as the list it is or the one constraint it holds: read
     * once, for what validating it holds it to and what a processor checks of it left out.
     *
     * @param FormConfigInterface<mixed> $config
     *
     * @return list<mixed>
     */
    private function ownConstraints(FormConfigInterface $config): array
    {
        $option = $this->resolveOption($config, 'constraints');

        return \is_array($option) ? array_values($option) : (null === $option ? [] : [$option]);
    }

    /**
     * The constraints a submitted value is held to: the field's own `constraints` option, then
     * the constraint attributes on the data-class property it binds. A constraint confined to
     * groups other than Default is left out — a request may never be validated against it.
     *
     * @param list<mixed>             $own      the field's own `constraints` option ({@see self::ownConstraints()})
     * @param ReflectionProperty|null $property the data-class property the field binds, if any
     *
     * @return list<Constraint>
     */
    private function collectConstraints(array $own, ?ReflectionProperty $property): array
    {
        $constraints = array_values(array_filter($own, static fn (mixed $constraint): bool => $constraint instanceof Constraint));
        if (null !== $property) {
            $constraints = [...$constraints, ...$this->propertyConstraints($property)];
        }

        return array_values(array_filter($constraints, HeldConstraints::validatedByDefault(...)));
    }

    /**
     * Whether the field's own `constraints` option holds a NotBlank or a NotNull at its top, in any
     * group: what a processor submitting with `clearMissing` off checks of a field left out, and all
     * it checks — not one a Sequentially holds, which only validating a submitted value reaches.
     *
     * @param list<mixed> $own the field's own `constraints` option ({@see self::ownConstraints()})
     */
    private static function refusedMissing(array $own): bool
    {
        return array_any($own, static fn (mixed $constraint): bool => $constraint instanceof NotBlank || $constraint instanceof NotNull);
    }

    /**
     * @return list<Constraint>
     */
    private function propertyConstraints(ReflectionProperty $property): array
    {
        $constraints = [];
        foreach ($property->getAttributes(Constraint::class, ReflectionAttribute::IS_INSTANCEOF) as $attribute) {
            try {
                $constraints[] = $attribute->newInstance();
            } catch (Throwable $exception) {
                // The application cannot validate against it either; named here rather than
                // left to abandon a PHPStan run, as a form that cannot be built is.
                throw new RuntimeException(\sprintf(
                    'Constraint #[%s] on "%s::$%s" cannot be read for inspection: %s',
                    $attribute->getName(),
                    $property->getDeclaringClass()->getName(),
                    $property->getName(),
                    $exception->getMessage(),
                ), previous: $exception);
            }
        }

        return $constraints;
    }

    /**
     * The property a field's value is written to, when its path names one directly on the data
     * class. A deeper path (`address.street`) or an index (`[street]`) binds no property of its own.
     */
    private function boundProperty(?string $ownerClass, string $propertyPath): ?ReflectionProperty
    {
        if (null === $ownerClass || !class_exists($ownerClass) || 1 !== preg_match('/^\w+$/', $propertyPath) || !property_exists($ownerClass, $propertyPath)) {
            return null;
        }

        return new ReflectionProperty($ownerClass, $propertyPath);
    }

    /**
     * A collection's entries do not exist on the builder — only a prototype does — so its entry type
     * is built on its own, with the collection's `entry_options` as each entry is: the emitters get
     * the shape of an item, not an opaque entry class, and what an item is held to. Those its type
     * doesn't define are left out: they belong to a form extension the application loads and
     * inspection doesn't (`csrf_protection`, a documentation bundle's), and say nothing it reads.
     *
     * @param FormConfigInterface<mixed> $config
     *
     * @return FormBuilderInterface<mixed>|null null for a field that is no collection
     */
    private function entryBuilder(FormConfigInterface $config): ?FormBuilderInterface
    {
        $entryTypeClass = $this->resolveEntryTypeClass($config);
        if (null === $entryTypeClass) {
            return null;
        }

        $entryOptions = $this->resolveOption($config, 'entry_options');
        $entryOptions = \is_array($entryOptions) ? $entryOptions : [];

        try {
            if (null !== $this->registry) {
                $defined = $this->registry->getType($entryTypeClass)->getOptionsResolver()->getDefinedOptions();
                $entryOptions = array_intersect_key($entryOptions, array_flip($defined));
            }

            return $this->formFactory->createNamedBuilder(
                name: '__entry__',
                type: $entryTypeClass,
                options: $entryOptions,
            );
        } catch (OptionsException|FormException $exception) {
            // Same fact as a top-level form that cannot be built, one level down: a collection
            // whose entry type needs options — an EnumType without its `class`, say — cannot be
            // inspected either. This build sits inside collectFields(), which runs *outside*
            // inspect()'s try, so without catching it here the exception leaves the inspector
            // entirely and PHPStan reports an internal error and abandons the whole run rather
            // than reporting the one form.
            throw new RuntimeException(\sprintf(
                'Collection entry type "%s" cannot be built for inspection: %s Give the option a default, or keep the form off the contract surface.',
                $entryTypeClass,
                $exception->getMessage(),
            ), previous: $exception);
        }
    }

    /**
     * @param class-string $formClass
     * @phpstan-assert class-string<FormTypeInterface<mixed>> $formClass
     */
    private function assertFormTypeInterface(string $formClass): void
    {
        if (is_a($formClass, FormTypeInterface::class, true)) {
            return;
        }

        throw new RuntimeException(\sprintf(
            'Form class "%s" must implement "%s".',
            $formClass,
            FormTypeInterface::class,
        ));
    }

    /**
     * @param class-string $formClass
     * @phpstan-assert class-string<ContractFormType<object>> $formClass
     */
    private function assertContractFormType(string $formClass): void
    {
        if (is_a($formClass, ContractFormType::class, true)) {
            return;
        }

        throw new RuntimeException(\sprintf(
            'Form class "%s" must implement "%s" to participate in TypeBridge request contracts.',
            $formClass,
            ContractFormType::class,
        ));
    }

    private function isFrameworkFormType(string $formClass): bool
    {
        return str_starts_with($formClass, 'Symfony\\Component\\Form\\');
    }

    /**
     * @param FormConfigInterface<mixed> $config
     */
    private function requiresContractMarker(FormConfigInterface $config): bool
    {
        return $config->getCompound() || null !== $config->getDataClass();
    }

    /**
     * @param FormConfigInterface<mixed> $config
     */
    private function resolvePropertyPath(FormConfigInterface $config, string $default): string
    {
        $propertyPath = $config->getPropertyPath();
        if (null === $propertyPath) {
            return $default;
        }

        return (string) $propertyPath;
    }

    /**
     * @param FormConfigInterface<mixed> $config
     */
    private function resolveEntryTypeClass(FormConfigInterface $config): ?string
    {
        $entryType = $this->resolveStringOption($config, 'entry_type');
        if (null === $entryType || !class_exists($entryType)) {
            return $entryType;
        }

        return is_a($entryType, FormTypeInterface::class, true) ? $entryType : null;
    }

    /**
     * @param FormBuilderInterface<mixed>|null $entry
     */
    private static function entryDataClass(?FormBuilderInterface $entry): ?string
    {
        /** @var class-string|null $dataClass */
        $dataClass = $entry?->getOption('data_class');

        return $dataClass;
    }

    /**
     * Whether the field holds a *list* of its leaf type rather than one of it.
     *
     * That is what `multiple` means on ChoiceType and on everything built on it — EnumType,
     * CountryType, an application's own choice-based type. It is also an ordinary option
     * name, which any form type is free to define for something else entirely, so the
     * option alone is not the question: the type has to be in the choice family, which is
     * a question about the *resolved* type's parent chain. EnumType does not extend
     * ChoiceType, it names it as its parent, so a class check answers it wrongly.
     *
     * @param FormConfigInterface<mixed> $config
     */
    private function isMultipleChoice(FormConfigInterface $config): bool
    {
        return $config->hasOption('multiple') && true === $config->getOption('multiple') && self::isOfType($config, ChoiceType::class);
    }

    /**
     * Whether the field is of a type's family: the type, or one built on it.
     *
     * @param FormConfigInterface<mixed>              $config
     * @param class-string<FormTypeInterface<mixed>> $family
     */
    private static function isOfType(FormConfigInterface $config, string $family): bool
    {
        for ($type = $config->getType(); null !== $type; $type = $type->getParent()) {
            if ($type->getInnerType() instanceof $family) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param FormConfigInterface<mixed> $config
     */
    private function resolveStringOption(FormConfigInterface $config, string $option): ?string
    {
        $value = $this->resolveOption($config, $option);

        return \is_string($value) ? $value : null;
    }

    /**
     * An option's value, or null where the field's type does not define it.
     *
     * @param FormConfigInterface<mixed> $config
     */
    private function resolveOption(FormConfigInterface $config, string $option): mixed
    {
        return $config->hasOption($option) ? $config->getOption($option) : null;
    }
}
