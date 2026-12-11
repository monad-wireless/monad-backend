<?php

namespace App\Controller\Admin;

use App\Admin\RunControl;
use App\Entity\QuestEnrollment;
use App\Enum\QuestEnrollmentStatus;
use App\Repository\QuestEnrollmentRepository;
use EasyCorp\Bundle\EasyAdminBundle\Attribute\AdminRoute;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Uid\Uuid;

/**
 * Quarantine and release for runs (Version20261023120000), from the two reading pages.
 *
 * Replaces the enrollment Delete button as the way to take a run out of the study: a delete
 * cascaded into step completions and left the recording, its scans and its S3 artefacts behind
 * unmarked. A quarantine changes nothing that was recorded. Every write is a POST with a session
 * CSRF token and redirects back to the page it came from, the OnboardingController pattern.
 *
 * The rules live in App\Admin\RunControl (2026-12-11), which the console API calls too.
 */
#[IsGranted('ROLE_SUPERADMIN')]
final class RunQuarantineController extends AbstractController
{
    public const CSRF = 'run-quarantine';

    public function __construct(
        private readonly QuestEnrollmentRepository $enrollments,
        private readonly RunControl $control,
    ) {
    }

    #[AdminRoute(path: '/runs/enrollments/{id}/quarantine', name: 'enrollment_quarantine', options: ['methods' => ['POST']])]
    public function quarantineEnrollment(string $id, Request $request): RedirectResponse
    {
        $enrollment = $this->guardedEnrollment($id, $request);
        $this->flash($this->control->quarantineRun($enrollment, $request->request->getString('reason')));

        return $this->redirectToRoute('admin_enrollment', ['id' => $id]);
    }

    #[AdminRoute(path: '/runs/enrollments/{id}/release', name: 'enrollment_release', options: ['methods' => ['POST']])]
    public function releaseEnrollment(string $id, Request $request): RedirectResponse
    {
        $enrollment = $this->guardedEnrollment($id, $request);
        $this->flash($this->control->releaseRun($enrollment));

        return $this->redirectToRoute('admin_enrollment', ['id' => $id]);
    }

    /**
     * The operator's run-state control (2026-11-23), from the run page and the person page.
     * `return=person` goes back to the walker's page, anything else to the run page.
     */
    #[AdminRoute(path: '/runs/enrollments/{id}/status', name: 'enrollment_status', options: ['methods' => ['POST']])]
    public function changeEnrollmentStatus(string $id, Request $request): RedirectResponse
    {
        $enrollment = $this->guardedEnrollment($id, $request);
        $this->flash($this->control->changeStatus($enrollment, QuestEnrollmentStatus::tryFrom($request->request->getString('status'))));

        $user = $enrollment->getUser();
        if ($request->request->getString('return') === 'person' && $user !== null) {
            return $this->redirectToRoute('admin_participant', ['id' => $user->getId()?->toRfc4122()]);
        }

        return $this->redirectToRoute('admin_enrollment', ['id' => $id]);
    }

    #[AdminRoute(path: '/runs/sessions/{id}/quarantine', name: 'recording_session_quarantine', options: ['methods' => ['POST']])]
    public function quarantineSession(string $id, Request $request): RedirectResponse
    {
        $this->guardCsrf($request);
        $this->flash($this->control->quarantineRecording($id, $request->request->getString('reason')));

        return $this->redirectToRoute('admin_recording_session', ['id' => $id]);
    }

    #[AdminRoute(path: '/runs/sessions/{id}/release', name: 'recording_session_release', options: ['methods' => ['POST']])]
    public function releaseSession(string $id, Request $request): RedirectResponse
    {
        $this->guardCsrf($request);
        $this->flash($this->control->releaseRecording($id));

        return $this->redirectToRoute('admin_recording_session', ['id' => $id]);
    }

    /** @param array{level: string, message: string} $result */
    private function flash(array $result): void
    {
        $this->addFlash($result['level'], $result['message']);
    }

    private function guardedEnrollment(string $id, Request $request): QuestEnrollment
    {
        $this->guardCsrf($request);
        $enrollment = Uuid::isValid($id) ? $this->enrollments->find(Uuid::fromString($id)) : null;
        if (!$enrollment instanceof QuestEnrollment) {
            throw new NotFoundHttpException('No enrollment with that id.');
        }

        return $enrollment;
    }

    private function guardCsrf(Request $request): void
    {
        if (!$this->isCsrfTokenValid(self::CSRF, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Stale form: reload the page and try again.');
        }
    }
}
