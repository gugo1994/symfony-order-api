<?php

declare(strict_types=1);

namespace App\Presentation\Http\DTO\Request;

use App\Domain\Entity\Customer;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

final readonly class CustomerRequest
{
    public function __construct(
        #[Assert\Length(max: Customer::EMAIL_LENGTH)]
        public string $email,
        #[Assert\NotBlank]
        public string $name,
    ) {
    }

    #[Assert\Callback]
    public function validateEmail(ExecutionContextInterface $context): void
    {
        if (!Customer::isValidEmail($this->email)) {
            $context->buildViolation('Enter a valid email address.')->atPath('email')->addViolation();
        }
    }
}
