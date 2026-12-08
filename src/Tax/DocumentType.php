<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Tax;

/** The Zoho document a tax decision is made for (§13.2). */
enum DocumentType: string
{
    case INVOICE = 'invoice';
    case RETAINER_INVOICE = 'retainer_invoice';
    case CREDIT_NOTE = 'credit_note';
}
