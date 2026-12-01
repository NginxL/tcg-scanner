<?php

declare(strict_types=1);

namespace App\Tests\User\Form;

use App\User\Form\EmailToStringTransformer;
use App\User\ValueObject\Email;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Form\Exception\TransformationFailedException;

#[CoversClass(EmailToStringTransformer::class)]
#[UsesClass(Email::class)]
final class EmailToStringTransformerTest extends TestCase
{
    public function testNullIsShownAsAnEmptyField(): void
    {
        self::assertSame('', new EmailToStringTransformer()->transform(null));
    }

    public function testAnEmailIsShownAsItsAddress(): void
    {
        self::assertSame('user@example.com', new EmailToStringTransformer()->transform(new Email('user@example.com')));
    }

    public function testAnythingElseCannotBeShown(): void
    {
        $this->expectException(TransformationFailedException::class);
        $this->expectExceptionMessage('Expected an Email value object.');

        new EmailToStringTransformer()->transform('user@example.com'); // @phpstan-ignore argument.type
    }

    public function testSubmittedTextBecomesANormalisedEmail(): void
    {
        $email = new EmailToStringTransformer()->reverseTransform('  User@Example.com ');

        self::assertInstanceOf(Email::class, $email);
        self::assertSame('user@example.com', $email->value());
    }

    public function testAnEmptyOrNonStringSubmissionBecomesNull(): void
    {
        $transformer = new EmailToStringTransformer();

        self::assertNull($transformer->reverseTransform(''));
        self::assertNull($transformer->reverseTransform(null));
        self::assertNull($transformer->reverseTransform(['user@example.com'])); // @phpstan-ignore argument.type
    }

    public function testAnInvalidAddressFailsTheTransformationAndKeepsTheCause(): void
    {
        try {
            new EmailToStringTransformer()->reverseTransform('not-an-email');
            self::fail('Expected a TransformationFailedException');
        } catch (TransformationFailedException $exception) {
            self::assertStringContainsString('not-an-email', $exception->getMessage());
            self::assertInstanceOf(\InvalidArgumentException::class, $exception->getPrevious());
        }
    }
}
