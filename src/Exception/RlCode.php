<?php

declare(strict_types=1);

namespace KaririCode\RateLimiter\Exception;

use KaririCode\Exception\CodeBlock;
use KaririCode\Exception\ErrorCode;
use Override;

/**
 * The error codes of kariricode/rate-limiter: block 8300–8399 of the
 * ecosystem registry under the prefix RL, so a log line that starts with
 * `[RL_8334]` names this package and one failure. The layout follows the
 * failure kinds:
 *
 *     8300–8309  caller error ....... ValidationException        (Validation)
 *     8310–8319  store failure ...... StoreUnavailableException  (Runtime)
 *     8320–8329  registry lookup .... UnknownLimiterException    (NotFound)
 *     8330–8339  configuration ...... ConfigurationException     (Configuration)
 *     8340–8399  reserved
 *
 * Preconditions: a code is stable API (registry rule 4). A case is never
 * renumbered and a retired value is never reused.
 *
 * Thread-safety: enum cases are immutable.
 *
 * Side effects: none.
 *
 * Example:
 *
 *     try {
 *         $limiter->attempt($key, cost: 500);
 *     } catch (ValidationException $e) {
 *         $e->errorCode;   // RlCode::CostAboveCapacity (8301)
 *     }
 *
 * References: KaririCode Spec V4.3.3 §8.4; kariricode/exception ErrorCode
 * and CODE-BLOCKS.md; ADR-009.
 *
 * @see https://github.com/KaririCode-PHP/exception/blob/main/CODE-BLOCKS.md
 */
enum RlCode: int implements ErrorCode
{
    case InvalidCost = 8300;
    case CostAboveCapacity = 8301;
    case InvalidDecision = 8302;
    case StoreUnreachable = 8310;
    case CommandRejected = 8311;
    case MalformedReply = 8312;
    case UnknownLimiter = 8320;
    case InvalidQuota = 8330;
    case InvalidScaleFactor = 8331;
    case InvalidName = 8332;
    case InvalidTiers = 8333;
    case WeakSecret = 8334;
    case InvalidFloor = 8335;
    case InvalidWindow = 8336;
    case InvalidCostSetting = 8337;

    #[Override]
    public static function prefix(): string
    {
        return 'RL';
    }

    #[Override]
    public static function block(): CodeBlock
    {
        return new CodeBlock(8300, 8399);
    }
}
