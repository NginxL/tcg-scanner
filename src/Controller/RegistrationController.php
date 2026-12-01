<?php

declare(strict_types=1);

namespace App\Controller;

use App\User\Entity\User;
use App\User\Form\RegistrationFormType;
use App\User\Form\ResendVerificationFormType;
use App\User\Security\EmailVerifier;
use App\User\ValueObject\Email;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use SymfonyCasts\Bundle\VerifyEmail\Exception\VerifyEmailExceptionInterface;

class RegistrationController extends AbstractController
{
    public function __construct(
        private readonly EmailVerifier $emailVerifier,
        private readonly \Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface $userPasswordHasher,
        private readonly \Doctrine\ORM\EntityManagerInterface $entityManager,
        private readonly \Symfony\Contracts\Translation\TranslatorInterface $translator,
        private readonly \App\User\Repository\UserRepositoryInterface $userRepository,
        #[Autowire('%app.mailer_from%')]
        private readonly string $mailerFrom,
        #[Autowire('%app.name%')]
        private readonly string $appName,
        #[Autowire('%env(bool:REGISTRATION_ENABLED)%')]
        private readonly bool $registrationEnabled,
        #[Autowire(service: 'limiter.registration')]
        private readonly RateLimiterFactoryInterface $registrationLimiter,
        #[Autowire(service: 'limiter.verification_resend')]
        private readonly RateLimiterFactoryInterface $resendLimiter,
        private readonly MailerInterface $mailer,
    ) {
    }

    #[Route('/register', name: 'app_register')]
    public function register(Request $request): Response
    {
        if (! $this->registrationEnabled) {
            throw $this->createNotFoundException();
        }

        if ($request->isMethod(Request::METHOD_POST) && ! $this->registrationLimiter->create($request->getClientIp() ?? 'unknown')->consume()->isAccepted()) {
            return new Response($this->translator->trans('register.too_many'), Response::HTTP_TOO_MANY_REQUESTS);
        }

        $user = new User();
        $form = $this->createForm(RegistrationFormType::class, $user);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $plainPassword = $form->get('plainPassword')->getData();
            \assert(\is_string($plainPassword));

            // Hash before looking the address up, so a taken address does not answer measurably faster.
            $user->setPassword($this->userPasswordHasher->hashPassword($user, $plainPassword));

            $this->registerOrNotify($user, $request->getLocale());

            // The same answer whether the address was new or already had an account (no account enumeration).
            $this->addFlash('success', $this->translator->trans('register.flash.confirm'));

            return $this->redirectToRoute('app_login');
        }

        return $this->render('registration/register.html.twig', [
            'registrationForm' => $form,
        ]);
    }

    #[Route('/verify/resend', name: 'app_verify_resend', methods: ['GET', 'POST'])]
    public function resendVerification(Request $request): Response
    {
        if (! $this->registrationEnabled) {
            throw $this->createNotFoundException();
        }

        if ($request->isMethod(Request::METHOD_POST) && ! $this->resendLimiter->create($request->getClientIp() ?? 'unknown')->consume()->isAccepted()) {
            return new Response($this->translator->trans('resend.too_many'), Response::HTTP_TOO_MANY_REQUESTS);
        }

        $form = $this->createForm(ResendVerificationFormType::class);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $email = $form->get('email')->getData();
            \assert($email instanceof Email);

            // A mail goes out only for an existing, unverified account; the answer is the same in every case.
            $user = $this->userRepository->findOneByEmail($email);
            if ($user instanceof User && ! $user->isVerified()) {
                $this->sendConfirmation($user, $request->getLocale());
            }

            $this->addFlash('success', $this->translator->trans('resend.flash'));

            return $this->redirectToRoute('app_login');
        }

        return $this->render('registration/resend.html.twig', [
            'resendForm' => $form,
        ]);
    }

    #[Route('/verify/email', name: 'app_verify_email')]
    public function verifyUserEmail(Request $request): Response
    {
        // Failures go to the login page: /register is 404 while registration is disabled.
        $id = filter_var($request->query->get('id'), FILTER_VALIDATE_INT);
        $user = $id === false ? null : $this->userRepository->find($id);

        if (! $user instanceof User) {
            return $this->redirectToRoute('app_login');
        }

        // validate email confirmation link, sets User::isVerified=true and persists
        try {
            $this->emailVerifier->handleEmailConfirmation($request, $user);
        } catch (VerifyEmailExceptionInterface $exception) {
            $this->addFlash('verify_email_error', $this->translator->trans($exception->getReason(), [], 'VerifyEmailBundle'));

            return $this->redirectToRoute('app_login');
        }

        $this->addFlash('success', $this->translator->trans('verify.flash.done'));

        return $this->redirectToRoute('app_login');
    }

    /**
     * Creates the account and sends the confirmation mail, or, when the address already has an account, creates
     * nothing and sends that account a notice instead.
     */
    private function registerOrNotify(User $user, string $locale): void
    {
        $email = $user->getEmail();
        \assert($email instanceof Email);

        $created = false;
        if (! $this->userRepository->findOneByEmail($email) instanceof User) {
            try {
                $this->entityManager->persist($user);
                $this->entityManager->flush();
                $created = true;
            } catch (UniqueConstraintViolationException) {
                // A concurrent registration won the race for this address; handled like any existing account.
            }
        }

        if ($created) {
            $this->sendConfirmation($user, $locale);

            return;
        }

        $this->mailer->send(
            new TemplatedEmail()
                ->from(new Address($this->mailerFrom, $this->appName))
                ->to($email->value())
                ->locale($locale)
                ->subject($this->translator->trans('mail.exists.subject', [], null, $locale))
                ->htmlTemplate('registration/already_registered_email.html.twig')
                ->context([
                    'locale' => $locale,
                ])
        );
    }

    private function sendConfirmation(User $user, string $locale): void
    {
        $this->emailVerifier->sendEmailConfirmation(
            'app_verify_email',
            $user,
            new TemplatedEmail()
                ->from(new Address($this->mailerFrom, $this->appName))
                ->to($user->getEmail()?->value() ?? '')
                ->locale($locale)
                ->subject($this->translator->trans('mail.confirm.subject', [], null, $locale))
                ->htmlTemplate('registration/confirmation_email.html.twig')
                ->context([
                    'locale' => $locale,
                ])
        );
    }
}
