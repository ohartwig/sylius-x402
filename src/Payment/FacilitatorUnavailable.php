<?php

// SPDX-FileCopyrightText: 2026 Kai Ole Hartwig <mail@ole-hartwig.eu>
// SPDX-License-Identifier: MIT

declare(strict_types=1);

namespace Koh\SyliusX402\Payment;

/**
 * The facilitator could not give an answer: unreachable, timed out, a server
 * error or a body that is not JSON. Internal; callers see a 402.
 *
 * @internal
 */
final class FacilitatorUnavailable extends \RuntimeException
{
}
