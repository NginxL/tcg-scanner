<?php

declare(strict_types=1);

namespace App\Tests\User\Form;

use App\User\Entity\User;
use App\User\Form\EmailToStringTransformer;
use App\User\Form\RegistrationFormType;
use App\User\Form\ResendVerificationFormType;
use App\User\ValueObject\Email;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormView;

#[CoversClass(RegistrationFormType::class)]
#[CoversClass(ResendVerificationFormType::class)]
#[UsesClass(EmailToStringTransformer::class)]
#[UsesClass(Email::class)]
#[UsesClass(User::class)]
final class FormTypesTest extends KernelTestCase
{
    private FormFactoryInterface $forms;

    #[\Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $forms = self::getContainer()->get(FormFactoryInterface::class);
        \assert($forms instanceof FormFactoryInterface);
        $this->forms = $forms;
    }

    public function testRegistrationFormFillsTheUserWithANormalisedEmailButNotThePassword(): void
    {
        $user = new User();
        $form = $this->forms->create(RegistrationFormType::class, $user, [
            'csrf_protection' => false,
        ]);

        $form->submit([
            'email' => '  New.User@Example.com ',
            'plainPassword' => 'a long enough passphrase',
        ]);

        self::assertTrue($form->isValid(), (string) $form->getErrors(true));
        self::assertSame('new.user@example.com', $user->getEmail()?->value());
        self::assertSame('a long enough passphrase', $form->get('plainPassword')->getData());
        self::assertSame('', $user->getPassword(), 'the password is hashed by the controller, never mapped');
    }

    public function testRegistrationFormBuildsAUserWhenNoneIsGiven(): void
    {
        $form = $this->forms->create(RegistrationFormType::class, null, [
            'csrf_protection' => false,
        ]);

        $form->submit([
            'email' => 'fresh@example.com',
            'plainPassword' => 'a long enough passphrase',
        ]);

        $user = $form->getData();
        self::assertInstanceOf(User::class, $user);
        self::assertSame('fresh@example.com', $user->getEmail()?->value());
    }

    public function testRegistrationFormRejectsAnInvalidAddress(): void
    {
        $form = $this->forms->create(RegistrationFormType::class, new User(), [
            'csrf_protection' => false,
        ]);

        $form->submit([
            'email' => 'not-an-email',
            'plainPassword' => 'a long enough passphrase',
        ]);

        self::assertFalse($form->isValid());
        self::assertFalse($form->get('email')->isSynchronized(), 'the address must fail the transformation to an Email');
    }

    public function testRegistrationFormRejectsAMissingAddress(): void
    {
        $form = $this->forms->create(RegistrationFormType::class, new User(), [
            'csrf_protection' => false,
        ]);

        $form->submit([
            'email' => '',
            'plainPassword' => 'a long enough passphrase',
        ]);

        self::assertFalse($form->isValid());
        self::assertGreaterThan(0, $form->get('email')->getErrors()->count());
    }

    public function testRegistrationFormRejectsAWeakPassword(): void
    {
        $form = $this->forms->create(RegistrationFormType::class, new User(), [
            'csrf_protection' => false,
        ]);

        $form->submit([
            'email' => 'user@example.com',
            'plainPassword' => 'short',
        ]);

        self::assertFalse($form->isValid());
        self::assertGreaterThan(0, $form->get('plainPassword')->getErrors()->count());
    }

    public function testRegistrationFormAsksBrowsersForANewPassword(): void
    {
        $view = $this->forms->create(RegistrationFormType::class, new User())->createView();

        self::assertSame('new-password', $this->attributes($view, 'plainPassword')['autocomplete'] ?? null);
    }

    public function testResendFormYieldsAnEmailObject(): void
    {
        $form = $this->forms->create(ResendVerificationFormType::class, null, [
            'csrf_protection' => false,
        ]);

        $form->submit([
            'email' => 'Someone@Example.com',
        ]);

        self::assertTrue($form->isValid());
        $email = $form->get('email')->getData();
        self::assertInstanceOf(Email::class, $email);
        self::assertSame('someone@example.com', $email->value());
    }

    public function testResendFormRejectsAMissingAddress(): void
    {
        $form = $this->forms->create(ResendVerificationFormType::class, null, [
            'csrf_protection' => false,
        ]);

        $form->submit([
            'email' => '',
        ]);

        self::assertFalse($form->isValid());
    }

    public function testResendFormHintsAtAnEmailInput(): void
    {
        $view = $this->forms->create(ResendVerificationFormType::class)->createView();

        self::assertSame('email', $this->attributes($view, 'email')['autocomplete'] ?? null);
        self::assertSame('email', $this->attributes($view, 'email')['inputmode'] ?? null);
    }

    /**
     * @return array<array-key, mixed>
     */
    private function attributes(FormView $view, string $child): array
    {
        $attributes = $view[$child]->vars['attr'] ?? [];

        return \is_array($attributes) ? $attributes : [];
    }
}
