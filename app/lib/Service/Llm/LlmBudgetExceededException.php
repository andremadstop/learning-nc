<?php
declare(strict_types=1);

namespace OCA\Learning\Service\Llm;

/**
 * This server's own limit refused the call (LlmBudget): nothing was sent. A rate limit of the
 * provider has the same category, but there the request had already gone out.
 */
class LlmBudgetExceededException extends LlmProviderException {
    public function __construct() {
        parent::__construct('rate_limit');
    }
}
