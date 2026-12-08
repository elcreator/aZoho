<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Tax;

/** The line kind of the `azoho.tax` key (§13.2). Document-level rows use `document` instead. */
enum LineKind: string
{
    case PRODUCT = 'product';
    case SERVICE = 'service';
    case SHIPPING = 'shipping';
    // Deposit or retainer line.
    case ADVANCE = 'advance';
    // Single-line partial refund credit note.
    case REFUND = 'refund';
    // Rounding or cost mismatch.
    case ADJUSTMENT = 'adjustment';
}
