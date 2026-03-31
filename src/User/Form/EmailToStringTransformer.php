<?php

declare(strict_types=1);

namespace App\User\Form;

use App\User\ValueObject\Email;
use Symfony\Component\Form\DataTransformerInterface;
use Symfony\Component\Form\Exception\TransformationFailedException;

/**
 * @implements DataTransformerInterface<Email|null, string>
 */
final class EmailToStringTransformer implements DataTransformerInterface
{
    /**
     * Transforms an Email VO to a string for the form field.
     */
    public function transform(mixed $value): string
    {
        if ($value === null) {
            return '';
        }

        if (! $value instanceof Email) {
            throw new TransformationFailedException('Expected an Email value object.');
        }

        return $value->value();
    }

    /**
     * Transforms a string from the form field to an Email VO.
     */
    public function reverseTransform(mixed $value): ?Email
    {
        if (! \is_string($value) || $value === '') {
            return null;
        }

        try {
            return new Email($value);
        } catch (\InvalidArgumentException $e) {
            throw new TransformationFailedException($e->getMessage(), 0, $e);
        }
    }
}
