<?php

declare(strict_types=1);

namespace App\Presentation\Http\ValueResolver;

use App\Domain\ValueObject\OrderRequestIdentity;
use App\Presentation\Http\DTO\Request\CreateOrderRequest;
use App\Presentation\Http\Exception\ValidationProblem;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Controller\ValueResolverInterface;
use Symfony\Component\HttpKernel\ControllerMetadata\ArgumentMetadata;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\UnsupportedMediaTypeHttpException;
use Symfony\Component\Validator\Validator\ValidatorInterface;

final readonly class CreateOrderRequestResolver implements ValueResolverInterface
{
    public function __construct(
        private OrderRequestDecoder $decoder,
        private ValidatorInterface $validator,
    ) {
    }

    /** @return iterable<CreateOrderRequest> */
    public function resolve(Request $request, ArgumentMetadata $argument): iterable
    {
        if (CreateOrderRequest::class !== $argument->getType()) {
            return [];
        }

        if ('json' !== $request->getContentTypeFormat()) {
            throw new UnsupportedMediaTypeHttpException();
        }

        $input = $this->decoder->decode($request->getContent(), $this->idempotencyKey($request));
        $errors = [];
        foreach ($this->validator->validate($input) as $violation) {
            $errors[] = ['field' => $violation->getPropertyPath(), 'message' => (string) $violation->getMessage()];
        }
        if ([] !== $errors) {
            throw new ValidationProblem($errors);
        }

        return [$input];
    }

    private function idempotencyKey(Request $request): ?string
    {
        $keys = $request->headers->all('Idempotency-Key');
        if ([] === $keys) {
            return null;
        }

        // Nginx can merge repeated header fields before they reach Symfony.
        if (1 !== count($keys) || !isset($keys[0]) || str_contains($keys[0], ',')) {
            throw new BadRequestHttpException();
        }

        $key = trim($keys[0], " \t");
        if (!mb_check_encoding($key, 'UTF-8') || '' === mb_trim($key)
            || mb_strlen($key) > OrderRequestIdentity::MAX_KEY_LENGTH || preg_match('/[\x00-\x1F\x7F]/', $key)) {
            throw new BadRequestHttpException();
        }

        return $key;
    }
}
