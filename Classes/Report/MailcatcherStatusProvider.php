<?php

declare(strict_types=1);

namespace OliverThiele\OtMailcatcher\Report;

use OliverThiele\OtMailcatcher\Service\ConfigurationValidator;
use OliverThiele\OtMailcatcher\Service\LabelProvider;
use OliverThiele\OtMailcatcher\Service\MailcatcherState;
use OliverThiele\OtMailcatcher\Service\MailcatcherStatus;
use TYPO3\CMS\Reports\Status;
use TYPO3\CMS\Reports\StatusProviderInterface;

final class MailcatcherStatusProvider implements StatusProviderInterface
{
    public function __construct(
        private readonly LabelProvider $labelProvider,
        private readonly ConfigurationValidator $configurationValidator,
    ) {
    }

    /**
     * @return Status[]
     */
    public function getStatus(): array
    {
        $status = $this->configurationValidator->getStatus();
        // The usual advice for ACTIVE is to switch the catcher off in the module,
        // which the enforced mode refuses.
        $messageLabelKey = MailcatcherState::isEnforced() && $status === MailcatcherStatus::ACTIVE
            ? 'report.active.enforcedMessage'
            : $status->getReportMessageLabelKey();

        // The administrator is the audience here, so this is the one place that
        // names files, variables and the missing line verbatim.
        $statuses = [
            new Status(
                $this->labelProvider->get('report.title'),
                $this->labelProvider->get($status->getReportValueLabelKey()),
                $this->labelProvider->get($messageLabelKey),
                $status->toContextualFeedbackSeverity()
            ),
        ];

        foreach ($this->configurationValidator->getEnvironmentFindings() as $finding) {
            $statuses[] = new Status(
                $this->labelProvider->get('report.title'),
                $this->labelProvider->get($finding->getMessageLabelKey()),
                $this->labelProvider->get($finding->getHintLabelKey()),
                $finding->severity->toContextualFeedbackSeverity()
            );
        }

        return $statuses;
    }

    public function getLabel(): string
    {
        return 'ot_mailcatcher';
    }
}
