<?php

declare(strict_types=1);

namespace App\User\Form;

use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Validator\Constraints\NotBlank;

/**
 * Only an address: the form must not tell whether it belongs to an account.
 *
 * @extends AbstractType<null>
 */
final class ResendVerificationFormType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->add('email', TextType::class, [
            'constraints' => [new NotBlank()],
            'attr' => [
                'autocomplete' => 'email',
                'inputmode' => 'email',
            ],
        ]);

        $builder->get('email')->addModelTransformer(new EmailToStringTransformer());
    }
}
