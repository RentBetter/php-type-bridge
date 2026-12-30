<?php

declare(strict_types=1);

namespace PTGS\TypeBridge\Tests\PHPStan\Fixtures\Form\Negative;

use PTGS\TypeBridge\Contract\ContractFormType;
use PTGS\TypeBridge\Tests\PHPStan\Fixtures\Form\Positive\LimitedTitleRequestType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CollectionType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * Its entries need a `limit` it doesn't give them, so a request with one would fail.
 *
 * @implements ContractFormType<ForgottenEntryOptionRequestData>
 */
final class ForgottenEntryOptionRequestType extends AbstractType implements ContractFormType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->add('titles', CollectionType::class, [
            'entry_type' => LimitedTitleRequestType::class,
            'allow_add' => true,
        ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => ForgottenEntryOptionRequestData::class,
        ]);
    }
}
