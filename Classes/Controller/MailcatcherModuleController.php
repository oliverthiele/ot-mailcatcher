<?php

declare(strict_types=1);

namespace OliverThiele\OtMailcatcher\Controller;

use OliverThiele\OtMailcatcher\Check\CheckRunner;
use OliverThiele\OtMailcatcher\Domain\Repository\CapturedMailRepository;
use OliverThiele\OtMailcatcher\Service\ConfigurationValidator;
use OliverThiele\OtMailcatcher\Service\LabelProvider;
use OliverThiele\OtMailcatcher\Service\MailcatcherState;
use OliverThiele\OtMailcatcher\Service\ResendService;
use Psr\Http\Message\ResponseInterface;
use TYPO3\CMS\Backend\Template\ModuleTemplate;
use TYPO3\CMS\Backend\Template\ModuleTemplateFactory;
use TYPO3\CMS\Core\Core\Environment;
use TYPO3\CMS\Core\Http\AllowedMethodsTrait;
use TYPO3\CMS\Core\Http\HtmlResponse;
use TYPO3\CMS\Core\Http\Response;
use TYPO3\CMS\Core\Page\PageRenderer;
use TYPO3\CMS\Core\Pagination\ArrayPaginator;
use TYPO3\CMS\Core\Pagination\SimplePagination;
use TYPO3\CMS\Core\Type\ContextualFeedbackSeverity;
use TYPO3\CMS\Extbase\Mvc\Controller\ActionController;

/**
 * Reviews the mails captured by FileTransport.
 *
 * The captured files carry no page context, so this is a "system" module rather
 * than a page-tree-bound "web" module.
 */
class MailcatcherModuleController extends ActionController
{
    use AllowedMethodsTrait;

    /**
     * Every listed mail is parsed and run through all rules, so the page size
     * bounds the cost of opening the module — after an incident on a live
     * system the catcher can hold thousands.
     */
    private const MAILS_PER_PAGE = 50;

    public function __construct(
        private readonly ModuleTemplateFactory $moduleTemplateFactory,
        private readonly CapturedMailRepository $capturedMailRepository,
        private readonly CheckRunner $checkRunner,
        private readonly LabelProvider $labelProvider,
        private readonly PageRenderer $pageRenderer,
        private readonly ConfigurationValidator $configurationValidator,
        private readonly ResendService $resendService,
    ) {
    }

    /**
     * Builds the module template with this controller's flash message queue.
     *
     * Without the queue, nothing this module reports ever reaches the screen.
     * The core layout renders one specific queue —
     * <f:flashMessages queueIdentifier="{flashMessageQueueIdentifier}" /> — and
     * that identifier comes from ModuleTemplate, while addFlashMessage() writes
     * into Extbase's own plugin-namespaced queue. The two only meet if they are
     * connected here.
     */
    private function createModuleTemplate(): ModuleTemplate
    {
        return $this->moduleTemplateFactory->create($this->request)
            ->setFlashMessageQueue($this->getFlashMessageQueue());
    }

    public function indexAction(int $currentPage = 1): ResponseInterface
    {
        // Paginated by identifier: the file names alone give the order, so only
        // the mails on the current page are opened. A page beyond the last one
        // is moved back to it by the paginator.
        $identifiers = $this->capturedMailRepository->findIdentifiers();
        $paginator = new ArrayPaginator($identifiers, max(1, $currentPage), self::MAILS_PER_PAGE);

        $mails = [];
        foreach ($this->capturedMailRepository->findListEntries($paginator->getPaginatedItems()) as $mail) {
            $results = $this->checkRunner->run($mail);
            $mails[] = [
                'mail' => $mail->withCheckResults($results),
                'highestSeverity' => $this->checkRunner->getHighestSeverity($results),
            ];
        }

        $moduleTemplate = $this->createModuleTemplate();
        $moduleTemplate->assignMultiple([
            'mails' => $mails,
            'totalCount' => count($identifiers),
            'currentPage' => $paginator->getCurrentPageNumber(),
            'pagination' => new SimplePagination($paginator),
            'isEnabled' => MailcatcherState::isEnabled(),
            // Resending is refused in both cases, so the button is not offered.
            'canResend' => !MailcatcherState::isEnabled() && !MailcatcherState::isWired(),
            'isAllowed' => MailcatcherState::isAllowed(),
            'isEnforced' => MailcatcherState::isEnforced(),
            // Not offered where the environment decides — see toggleAction().
            'canToggle' => MailcatcherState::isAllowed() && !MailcatcherState::isEnforced(),
            'status' => $this->configurationValidator->getStatus(),
            'enabledSince' => MailcatcherState::getEnabledSince()?->format('d.m.Y H:i'),
            'environmentFindings' => $this->configurationValidator->getEnvironmentFindings(),
            'storageDirectory' => MailcatcherState::getStorageDirectory(),
        ]);

        return $moduleTemplate->renderResponse('MailcatcherModule/Index');
    }

    public function showAction(string $identifier, string $remoteImages = '0', int $currentPage = 1): ResponseInterface
    {
        $mail = $this->capturedMailRepository->findByIdentifier($identifier);
        if ($mail === null) {
            $this->addFlashMessage(
                $this->labelProvider->get('flash.notFound.message'),
                '',
                ContextualFeedbackSeverity::ERROR
            );
            return $this->redirect('index');
        }

        $mail = $mail->withCheckResults($this->checkRunner->run($mail));

        // The backend does not wire data-bs-toggle="tab" on its own — Bootstrap's
        // JavaScript is in the importmap but never loaded, so without this the
        // tab buttons change state while their panes stay hidden.
        $this->pageRenderer->loadJavaScriptModule('@typo3/backend/tab.js');

        $loadRemoteImages = $remoteImages === '1';
        $moduleTemplate = $this->createModuleTemplate();
        $moduleTemplate->assignMultiple([
            'mail' => $mail,
            'remoteImages' => $loadRemoteImages,
            'currentPage' => max(1, $currentPage),
            'bodyUri' => $this->uriBuilder->reset()->uriFor('body', ['identifier' => $identifier, 'remoteImages' => $loadRemoteImages ? '1' : '0']),
        ]);

        return $moduleTemplate->renderResponse('MailcatcherModule/Show');
    }

    /**
     * Delivers the mail's HTML part on its own, to be shown inside a sandboxed
     * iframe. Never rendered into the module template: the content is foreign
     * and must not share the backend document.
     */
    public function bodyAction(string $identifier, string $remoteImages = '0'): ResponseInterface
    {
        // Embedded images arrive as data: URIs, so they show without relaxing
        // img-src beyond what is set below.
        $htmlBody = $this->capturedMailRepository->findPreviewHtml($identifier);
        if ($htmlBody === null) {
            return new HtmlResponse('', 404);
        }

        // Own CSP for this one response. TYPO3's CSP middleware leaves a response
        // alone once it carries its own header (ContentSecurityPolicyHeaders::process()),
        // so this stays scoped to the preview and does not relax the backend.
        // Scripts and frames stay denied through `default-src 'none'` on top of
        // the iframe's sandbox attribute; form-action, base-uri and
        // frame-ancestors do not fall back to default-src and are set on their own.
        //
        // Remote images only on request: a captured mail is often real customer
        // mail, and its images include tracking pixels that report who opened it
        // and when — and would fetch same-origin URLs with the backend cookie.
        $imageSources = $remoteImages === '1' ? '* data:' : 'data:';

        return (new HtmlResponse($htmlBody))
            ->withHeader(
                'Content-Security-Policy',
                "default-src 'none'; img-src " . $imageSources . "; style-src * 'unsafe-inline'; font-src * data:; "
                . "form-action 'none'; base-uri 'none'; frame-ancestors 'self'"
            )
            ->withHeader('X-Content-Type-Options', 'nosniff');
    }

    public function attachmentAction(string $identifier, int $part): ResponseInterface
    {
        $attachment = $this->capturedMailRepository->getAttachment($identifier, $part);
        if ($attachment === null) {
            return new HtmlResponse('', 404);
        }

        $response = new Response();
        $response->getBody()->write($attachment['content']);

        // The file name comes from the mail. Control characters would make the
        // header invalid; a plain ASCII fallback plus the RFC 5987 form keeps
        // umlauts intact in every browser.
        $fileName = (string)preg_replace('/[\x00-\x1F\x7F"\\\\]/', '', $attachment['fileName']);
        $asciiFileName = (string)preg_replace('/[^\x20-\x7E]/', '_', $fileName);
        $contentType = preg_match('/^[\w.+-]+\/[\w.+-]+$/', $attachment['mimeType']) === 1
            ? $attachment['mimeType']
            : 'application/octet-stream';

        return $response
            ->withHeader('Content-Type', $contentType)
            ->withHeader('X-Content-Type-Options', 'nosniff')
            ->withHeader(
                'Content-Disposition',
                'attachment; filename="' . $asciiFileName . '"; filename*=UTF-8\'\'' . rawurlencode($fileName)
            );
    }

    public function initializeToggleAction(): void
    {
        $this->assertAllowedHttpMethod($this->request, 'POST');
    }

    public function toggleAction(): ResponseInterface
    {
        if (!MailcatcherState::isAllowed()) {
            $this->addFlashMessage(
                $this->labelProvider->get('flash.notAllowed.message'),
                '',
                ContextualFeedbackSeverity::ERROR
            );
            return $this->redirect('index');
        }

        // The template does not offer the switch in this mode; a request sent
        // anyway — an old tab, a crafted form — ends here.
        if (MailcatcherState::isEnforced()) {
            $this->addFlashMessage(
                $this->labelProvider->get('flash.enforced.message'),
                '',
                ContextualFeedbackSeverity::ERROR
            );
            return $this->redirect('index');
        }

        $enabled = !MailcatcherState::isEnabled();
        MailcatcherState::setEnabled($enabled);

        $this->addFlashMessage(
            $this->labelProvider->get($enabled ? 'flash.enabled.message' : 'flash.disabled.message'),
            '',
            $enabled ? ContextualFeedbackSeverity::WARNING : ContextualFeedbackSeverity::OK
        );

        return $this->redirect('index');
    }

    public function initializeDeleteAction(): void
    {
        $this->assertAllowedHttpMethod($this->request, 'POST');
    }

    public function deleteAction(string $identifier, int $currentPage = 1): ResponseInterface
    {
        if (!$this->capturedMailRepository->delete($identifier)) {
            $this->addFlashMessage(
                $this->labelProvider->get('flash.deleteFailed.message'),
                '',
                ContextualFeedbackSeverity::ERROR
            );
        }

        // Back to the page the mail was on, so working through a long list does
        // not restart at the top after every click.
        return $this->redirect('index', null, null, ['currentPage' => $currentPage]);
    }

    public function initializeDeleteAllAction(): void
    {
        $this->assertAllowedHttpMethod($this->request, 'POST');
    }

    /**
     * Asks before the captured mails are destroyed.
     *
     * A rendered step rather than a JavaScript dialog: it works regardless of
     * what the backend loads, it survives a reload, and the friction is the
     * point — on a live system this decides whether real customer mail that
     * nobody has received yet is destroyed.
     */
    public function confirmDeleteAllAction(): ResponseInterface
    {
        $moduleTemplate = $this->createModuleTemplate();
        $moduleTemplate->assignMultiple([
            'count' => $this->capturedMailRepository->countAll(),
            'isProduction' => Environment::getContext()->isProduction(),
        ]);

        return $moduleTemplate->renderResponse('MailcatcherModule/ConfirmDeleteAll');
    }

    public function deleteAllAction(): ResponseInterface
    {
        $deleted = $this->capturedMailRepository->deleteAll();

        $this->addFlashMessage(
            sprintf($this->labelProvider->get('flash.deletedAll.message'), $deleted)
        );

        return $this->redirect('index');
    }

    public function initializeResendAction(): void
    {
        $this->assertAllowedHttpMethod($this->request, 'POST');
    }

    public function resendAction(string $identifier, int $currentPage = 1): ResponseInterface
    {
        try {
            $error = $this->resendService->resendOne($identifier);
        } catch (\RuntimeException $exception) {
            $this->addFlashMessage($exception->getMessage(), '', ContextualFeedbackSeverity::ERROR);
            return $this->redirect('index', null, null, ['currentPage' => $currentPage]);
        }

        if ($error === null) {
            $this->addFlashMessage(
                $this->labelProvider->get('flash.resent.message'),
                '',
                ContextualFeedbackSeverity::OK
            );
        } else {
            $this->addFlashMessage($error, '', ContextualFeedbackSeverity::ERROR);
        }

        return $this->redirect('index', null, null, ['currentPage' => $currentPage]);
    }
}
