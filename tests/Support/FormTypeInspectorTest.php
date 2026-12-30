<?php

declare(strict_types=1);

namespace PTGS\TypeBridge\Tests\Support;

use PHPUnit\Framework\TestCase;
use PTGS\TypeBridge\Model\CollectedFormField;
use PTGS\TypeBridge\Support\FormTypeInspector;
use PTGS\TypeBridge\Tests\Fixture\BlankValueFixtures\Notes\Form\AliasListType;
use PTGS\TypeBridge\Tests\Fixture\BlankValueFixtures\Notes\Form\CodeBatchType;
use PTGS\TypeBridge\Tests\Fixture\BlankValueFixtures\Notes\Form\CountedBlankType;
use PTGS\TypeBridge\Tests\Fixture\BlankValueFixtures\Notes\Form\NoteType;
use PTGS\TypeBridge\Tests\Fixture\BlankValueFixtures\Notes\Form\TagListType;
use PTGS\TypeBridge\Tests\Fixture\BlankValueFixtures\Notes\Form\YearlyTotalsType;
use PTGS\TypeBridge\Tests\Fixture\BlankValueFixtures\Notes\Form\UppercasedCodeType;
use PTGS\TypeBridge\Tests\Fixture\RecursiveFormFixtures\Outlines\Form\CommentType;
use PTGS\TypeBridge\Tests\Fixture\RecursiveFormFixtures\Outlines\Form\OutlineType;
use PTGS\TypeBridge\Tests\Fixture\RecursiveFormFixtures\Outlines\Form\SectionType;
use PTGS\TypeBridge\Tests\Fixture\Fixtures\Projects\Form\AddProjectNotesRequestType;
use PTGS\TypeBridge\Tests\Fixture\Fixtures\Projects\Form\CreateProjectRequestType;
use PTGS\TypeBridge\Tests\Fixture\Fixtures\Projects\Form\ProjectNoteType;
use PTGS\TypeBridge\Tests\Fixture\OwnConstraintFixtures\Notes\Form\OwnConstraintsType;
use PTGS\TypeBridge\Tests\Fixture\RequiredQueryFixtures\Reports\Form\ReportStatusType;
use PTGS\TypeBridge\Tests\InvalidFixture\Fixtures\Inspector\Form\NestedBrokenRequestType;
use PTGS\TypeBridge\Tests\InvalidFixture\Fixtures\Inspector\Form\NonContractRootType;
use PTGS\TypeBridge\Tests\PHPStan\Fixtures\Form\Negative\ForgottenEntryOptionRequestType;
use PTGS\TypeBridge\Tests\PHPStan\Fixtures\Form\Positive\LimitedTitleRequestType;
use RuntimeException;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Constraints\NotNull;

final class FormTypeInspectorTest extends TestCase
{
    public function test_an_inspection_runs_no_application_code_for_a_blank_unless_asked(): void
    {
        // What a field left out becomes runs its `empty_data` — application code — which only a
        // tool reads: the TypeScript and the PHPStan rules inspect forms without it.
        CountedBlankType::$runs = 0;
        $inspector = new FormTypeInspector();
        $inspector->inspect(CountedBlankType::class);
        self::assertSame(0, CountedBlankType::$runs, "Neither the label's nor an entry's");

        // Asked, by the same inspector: read anew, not the inspection that skipped them.
        $withBlanks = $inspector->inspect(CountedBlankType::class, blanks: true);
        $fields = $withBlanks['fields'];
        self::assertSame('none', $fields[0]->blankValue);
        self::assertSame('none', $fields[1]->entryBlankValue);

        // An inspection with them has all one without has: a form inspected for both is read once,
        // the one without the blanks answered by the one with them.
        self::assertSame($withBlanks, $inspector->inspect(CountedBlankType::class));
    }

    public function test_a_field_is_refused_missing_where_its_own_constraints_hold_a_not_blank_at_their_top(): void
    {
        // As a processor submitting with `clearMissing` off asks of a field left out: the top of its
        // own `constraints` option, whatever their groups — not inside a Sequentially.
        $fields = array_column((new FormTypeInspector())->inspect(OwnConstraintsType::class)['fields'], null, 'name');

        self::assertTrue($fields['plain']->refusedMissing);
        self::assertFalse($fields['nested']->refusedMissing);
        self::assertTrue($fields['grouped']->refusedMissing);
    }

    public function test_it_inspects_contract_form_types_and_nested_custom_forms(): void
    {
        $inspected = (new FormTypeInspector())->inspect(CreateProjectRequestType::class);

        self::assertSame(
            'PTGS\\TypeBridge\\Tests\\Fixture\\Fixtures\\Projects\\Input\\CreateProjectRequestData',
            $inspected['dataClass'],
        );
        self::assertCount(1, $inspected['fields']);
        self::assertSame('project', $inspected['fields'][0]->name);
        self::assertSame(
            'PTGS\\TypeBridge\\Tests\\Fixture\\Fixtures\\Projects\\Form\\CreateProjectInputType',
            $inspected['fields'][0]->formTypeClass,
        );
        self::assertCount(5, $inspected['fields'][0]->children);
    }

    public function test_it_inspects_a_collection_entry_type_as_entry_children(): void
    {
        // The collection itself has no children on the builder — entries only exist once
        // data is bound — so the entry type is built on its own and its fields collected.
        $inspected = (new FormTypeInspector())->inspect(AddProjectNotesRequestType::class);

        [$notes, $labels] = $inspected['fields'];

        self::assertSame('notes', $notes->name);
        self::assertSame(ProjectNoteType::class, $notes->entryTypeClass);
        self::assertSame([], $notes->children);
        self::assertSame(['text', 'author'], array_map(static fn ($field) => $field->name, $notes->entryChildren));
        self::assertTrue($notes->entryCompound, 'Its entry is a form of fields');
        self::assertTrue($notes->entryChildren[0]->required);
        self::assertFalse($notes->entryChildren[1]->required);
        // What a field's constraints refuse is read as well as what its form says.
        self::assertInstanceOf(NotBlank::class, $notes->entryChildren[0]->constraints[0] ?? null, 'text carries NotBlank');
        self::assertSame([], $notes->entryChildren[1]->constraints);

        // A scalar entry has no fields to collect.
        self::assertSame('labels', $labels->name);
        self::assertSame(TextType::class, $labels->entryTypeClass);
        self::assertFalse($labels->entryCompound);
        self::assertSame([], $labels->entryChildren);
        self::assertFalse($labels->required);
    }

    public function test_it_rejects_top_level_forms_that_do_not_implement_contract_form_type(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage(NonContractRootType::class);

        (new FormTypeInspector())->inspect(NonContractRootType::class);
    }

    public function test_it_rejects_nested_custom_forms_that_do_not_implement_contract_form_type(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('BrokenLeafType');

        (new FormTypeInspector())->inspect(NestedBrokenRequestType::class);
    }

    public function test_a_form_is_built_with_the_options_it_provides(): void
    {
        [$title] = (new FormTypeInspector())->inspect(LimitedTitleRequestType::class)['fields'];

        self::assertInstanceOf(Length::class, $title->constraints[0] ?? null);
        self::assertSame(80, $title->constraints[0]->max);
    }

    public function test_an_option_a_form_provides_is_still_required_of_the_form_holding_it(): void
    {
        // Filled in for a collection's entries too, a form that forgot to pass it to them would read
        // as sound, and fail on the first request that sends an entry.
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('A field of form "' . ForgottenEntryOptionRequestType::class . '" cannot be built');

        (new FormTypeInspector())->inspect(ForgottenEntryOptionRequestType::class);
    }

    public function test_it_records_what_a_blank_value_reaches_validation_as(): void
    {
        // Left out of a request, sent as null or sent blank, a field is submitted null; what its
        // constraints are then asked about is what its form makes of that.
        $fields = array_column((new FormTypeInspector())->inspect(NoteType::class, blanks: true)['fields'], null, 'name');

        self::assertNull($fields['title']->blankValue, 'A blank text field reaches validation as null');
        self::assertSame('', $fields['code']->blankValue, "With empty_data '', TextType keeps it ''");
        self::assertNull($fields['count']->blankValue, "A number's transformer still makes it null");
        self::assertSame([], $fields['tags']->blankValue, 'A collection is emptied');
        self::assertSame([], $fields['kinds']->blankValue, 'A multiple choice chooses none');
        self::assertNull($fields['status']->blankValue, 'A single choice is none');
        self::assertFalse($fields['pinned']->blankValue, 'A checkbox is left unticked');
        self::assertSame('n/a', $fields['fallback']->blankValue, 'Its empty_data');
        self::assertSame(0, $fields['quantity']->blankValue, "Its empty_data, as the number's transformer reads it");
    }

    public function test_it_records_what_each_collection_entry_is_held_to(): void
    {
        $fields = array_column((new FormTypeInspector())->inspect(NoteType::class)['fields'], null, 'name');

        $kinds = array_map(static fn(object $constraint): string => $constraint::class, $fields['tags']->entryConstraints);
        sort($kinds);
        self::assertSame([NotBlank::class, NotNull::class], $kinds, 'Its entry_options constraints, and what an All on its property holds each entry to');
        self::assertSame([], $fields['title']->entryConstraints);
    }

    public function test_an_entry_is_held_to_what_its_type_sets_and_not_to_another_groups_constraints(): void
    {
        $fields = array_column((new FormTypeInspector())->inspect(NoteType::class)['fields'], null, 'name');

        $kinds = array_map(static fn(object $constraint): string => $constraint::class, $fields['labels']->entryConstraints);
        self::assertSame([NotNull::class], $kinds, 'LabelType sets a NotNull of its own');
        $kinds = array_map(static fn(object $constraint): string => $constraint::class, $fields['notes']->entryConstraints);
        self::assertSame([Length::class], $kinds, "A NotNull only in the 'strict' group never sees a request, given to the entry or by an All");
    }

    public function test_a_field_rebuilt_with_its_declared_contracts_keeps_what_the_form_does_to_it(): void
    {
        $fields = array_column((new FormTypeInspector())->inspect(NoteType::class, blanks: true)['fields'], null, 'name');

        self::assertSame('', $fields['code']->withDeclared([], [], null)->blankValue);
        self::assertFalse($fields['pinned']->withDeclared([], [], null)->blankValue);
        self::assertCount(2, $fields['tags']->withDeclared([], [], null)->entryConstraints);
    }

    public function test_it_records_what_a_blank_entry_reaches_validation_as(): void
    {
        $fields = array_column((new FormTypeInspector())->inspect(NoteType::class, blanks: true)['fields'], null, 'name');

        self::assertSame('', $fields['codes']->entryBlankValue, "Its entry_options give each entry empty_data ''");
        self::assertNull($fields['tags']->entryBlankValue);
        self::assertFalse($fields['flags']->entryBlankValue, 'An entry that is a checkbox is left unticked');
        self::assertNull($fields['title']->entryBlankValue, 'No entries at all');
        self::assertSame('', $fields['codes']->withDeclared([], [], null)->entryBlankValue);
    }

    public function test_it_records_whether_the_form_transforms_a_value_before_it_is_validated(): void
    {
        $fields = array_column((new FormTypeInspector())->inspect(NoteType::class)['fields'], null, 'name');

        self::assertFalse($fields['title']->transformsValue);
        self::assertFalse($fields['code']->transformsValue, "TextType's own transformer only makes a null ''");
        self::assertTrue($fields['count']->transformsValue, 'A number is read from what was sent');
        self::assertTrue($fields['ref']->transformsValue, 'A model transformer');
        self::assertTrue($fields['ref']->withDeclared([], [], null)->transformsValue);
    }

    public function test_a_field_named_by_number_is_read_by_that_name(): void
    {
        $fields = (new FormTypeInspector())->inspect(YearlyTotalsType::class)['fields'];

        self::assertSame(['2025', '2026'], array_map(static fn(CollectedFormField $field): string => $field->name, $fields));
    }

    public function test_an_expanded_choice_is_one_field_not_the_buttons_it_draws(): void
    {
        // Its radio buttons are children named 0, 1, … — none of them a field a request sends.
        $fields = array_column((new FormTypeInspector())->inspect(ReportStatusType::class)['fields'], null, 'name');

        self::assertSame(['open', 'closed'], $fields['status']->choiceValues);
        self::assertSame([], $fields['status']->children);
    }

    public function test_a_choice_or_an_all_nested_where_it_always_holds_is_read_too(): void
    {
        // A Sequentially's constraints hold as if written beside it: its Choice narrows the values,
        // its All holds each entry. One of them confined to another group, as a request is never
        // validated in, holds nothing.
        $fields = array_column((new FormTypeInspector())->inspect(NoteType::class)['fields'], null, 'name');

        self::assertSame(['bug', 'idea'], $fields['kind']->choiceValues);
        self::assertSame([NotNull::class], array_map(static fn(object $constraint): string => $constraint::class, $fields['refs']->entryConstraints));
    }

    public function test_an_entry_option_of_an_extension_inspection_does_not_load_is_no_matter(): void
    {
        // It means something to the application, not to what inspection reads; the entry is built
        // with the options its type has, and held to their constraints.
        $fields = array_column((new FormTypeInspector())->inspect(AliasListType::class)['fields'], null, 'name');

        self::assertSame([NotBlank::class], array_map(static fn(object $constraint): string => $constraint::class, $fields['aliases']->entryConstraints));
    }

    public function test_a_listener_of_the_form_holding_a_field_may_rewrite_it(): void
    {
        // The form's own PRE_SUBMIT listener rewrites its children's values before they are
        // validated: which it touches it doesn't say, so none is read as sent.
        $fields = array_column((new FormTypeInspector())->inspect(UppercasedCodeType::class)['fields'], null, 'name');

        self::assertTrue($fields['code']->transformsValue);
        self::assertTrue($fields['label']->transformsValue);
    }

    public function test_an_expanded_choice_entry_reads_what_it_is_sent_itself(): void
    {
        // Its radio buttons, named 0, 1, …, are no fields an entry is sent: each entry is a value.
        $fields = array_column((new FormTypeInspector())->inspect(TagListType::class)['fields'], null, 'name');

        self::assertSame([], $fields['tags']->entryChildren);
    }

    public function test_a_listener_rewrites_the_fields_of_the_form_it_is_on_alone(): void
    {
        // Embedded or as each entry, UppercasedCodeType's listener rewrites its fields; a collection's
        // resizing rewrites none of its entries'.
        $fields = array_column((new FormTypeInspector())->inspect(CodeBatchType::class)['fields'], null, 'name');
        $rewritten = static fn(array $children): array => array_map(static fn(CollectedFormField $child): bool => $child->transformsValue, array_column($children, null, 'name'));

        self::assertSame(['code' => true, 'label' => true], $rewritten($fields['code']->children));
        self::assertSame(['code' => true, 'label' => true], $rewritten($fields['codes']->entryChildren));
        self::assertSame(['code' => false, 'label' => false], $rewritten($fields['plainCodes']->entryChildren));
        self::assertSame(['code' => true, 'label' => true], $rewritten($fields['listedCodes']->entryChildren));
    }

    public function test_a_listener_that_rewrites_what_is_sent_transforms_it_too(): void
    {
        // Before it is validated, as a transformer would: UrlType given a default protocol adds it
        // to `example.com`, which the Regex then checks; a project's listener lowercases a slug.
        // Trimming is the `trim` option's to say, not this.
        $fields = array_column((new FormTypeInspector())->inspect(NoteType::class)['fields'], null, 'name');

        self::assertTrue($fields['site']->transformsValue, "UrlType's default protocol");
        self::assertTrue($fields['slug']->transformsValue, 'A PRE_SUBMIT listener of its own');
        self::assertFalse($fields['title']->transformsValue, 'Symfony\'s trim is no rewrite');
    }

    public function test_it_records_whether_the_form_trims_a_fields_value(): void
    {
        $fields = array_column((new FormTypeInspector())->inspect(\PTGS\TypeBridge\Tests\Fixture\ReimportedScopeFixtures\Reports\Form\ScopedReportFilterType::class)['fields'], null, 'name');

        self::assertTrue($fields['product']->trim, 'Symfony trims by default');
        self::assertFalse($fields['period']->trim);
    }

    public function test_a_collection_of_a_form_being_read_above_it_is_not_read_again(): void
    {
        // A section's sections are sections: each level is read once, and where the form being read
        // nests again, its entry is marked as that form rather than read forever.
        $fields = array_column((new FormTypeInspector())->inspect(SectionType::class)['fields'], null, 'name');

        self::assertTrue($fields['sections']->entryRecurses);
        self::assertSame([], $fields['sections']->entryChildren);
        self::assertSame(SectionType::class, $fields['sections']->entryTypeClass);
        self::assertFalse($fields['heading']->entryRecurses);

        $outline = array_column((new FormTypeInspector())->inspect(OutlineType::class)['fields'], null, 'name');
        self::assertFalse($outline['sections']->entryRecurses);
        $entry = array_column($outline['sections']->entryChildren, null, 'name');
        self::assertSame(['heading', 'sections'], array_keys($entry));
        self::assertTrue($entry['sections']->entryRecurses);

        // A comment's replies are comments built with other options — no replies of their own — so
        // they are read as built, not taken for the comment again.
        $comment = array_column((new FormTypeInspector())->inspect(CommentType::class)['fields'], null, 'name');
        self::assertFalse($comment['replies']->entryRecurses);
        self::assertSame(['body'], array_column($comment['replies']->entryChildren, 'name'));
    }
}
