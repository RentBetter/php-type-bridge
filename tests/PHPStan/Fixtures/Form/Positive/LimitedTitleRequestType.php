<?php

declare(strict_types=1);

namespace PTGS\TypeBridge\Tests\PHPStan\Fixtures\Form\Positive;

use PTGS\TypeBridge\Contract\ContractFormType;
use PTGS\TypeBridge\Contract\ProvidesContractOptions;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\Length;

/**
 * Its limit is the controller's to pass, and a form built without one is refused.
 *
 * @implements ContractFormType<LimitedTitleRequestData>
 */
final class LimitedTitleRequestType extends AbstractType implements ContractFormType, ProvidesContractOptions
{
    public static function contractOptions(): array
    {
        return ['limit' => 80];
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->add('title', TextType::class, ['constraints' => [new Length(max: $options['limit'])]]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => LimitedTitleRequestData::class,
        ]);
        $resolver->setRequired('limit');
        $resolver->setAllowedTypes('limit', 'int');
    }
}
