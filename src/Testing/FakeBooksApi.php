<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Testing;

/**
 * Zoho Books v3 resources needed by Gate A: organizations, contacts, items, invoices,
 * customer payments, credit notes (apply and refund), settings (taxes, currencies, tax
 * exemptions), the chart of accounts and invoice templates.
 *
 * Stateful: invoices start as `draft`, `status/sent` finalizes them, payments and credits
 * lower the balance and move the status to `partially_paid` / `paid`, void is refused once
 * money is applied. Every call but `GET /organizations` needs `organization_id` and a
 * `Zoho-oauthtoken` from the same data centre with a matching scope.
 */
final class FakeBooksApi
{
    /** Resource => scope module. Items under `settings` is to verify. */
    private const MODULES = [
        'organizations' => 'settings',
        'settings' => 'settings',
        'items' => 'settings',
        'contacts' => 'contacts',
        'invoices' => 'invoices',
        'customerpayments' => 'customerpayments',
        'creditnotes' => 'creditnotes',
        'chartofaccounts' => 'accountants',
    ];

    private const EPSILON = 0.00001;

    private string $orgId = '';

    public function __construct(private readonly FakeZohoBooks $fake)
    {
    }

    /** @param array<string, mixed> $query @param array<string, string> $headers */
    public function handle(string $method, string $dc, string $path, array $query, array|string $params, array $headers): FakeResponse
    {
        $prefix = FakeZohoBooks::API_PREFIX;

        if (!str_starts_with($path, $prefix . '/')) {
            return self::invalidUrl();
        }

        $segments = array_values(array_filter(explode('/', substr($path, strlen($prefix))), static fn (string $s) => $s !== ''));
        $resource = $segments[0] ?? '';

        if (!isset(self::MODULES[$resource])) {
            return self::invalidUrl();
        }

        $token = $this->token($dc, $headers);

        if ($token === null || !self::scopeAllows($token['scopes'], self::MODULES[$resource], self::operation($method, $segments))) {
            return self::error(401, FakeErrors::UNAUTHORIZED, 'You are not authorized to perform this operation');
        }

        $body = is_array($params) ? $params : [];

        try {
            if ($resource === 'organizations') {
                return $this->organizations($method, $dc, $segments);
            }

            $this->orgId = (string) ($query['organization_id'] ?? '');

            if ($this->orgId === '') {
                return self::error(400, FakeErrors::ORGANIZATION, 'Please send the organization_id.');
            }

            $organization = $this->fake->state()->organizations[$this->orgId] ?? null;

            if ($organization === null || $organization['dc'] !== $dc) {
                return self::error(400, FakeErrors::ORGANIZATION, 'You are not associated with this organization.');
            }

            return match ($resource) {
                'settings' => $this->settings($method, $segments),
                'chartofaccounts' => $this->chartOfAccounts($method, $segments, $query),
                'contacts' => $this->contacts($method, $segments, $query, $body),
                'items' => $this->items($method, $segments, $query, $body),
                'invoices' => $this->invoices($method, $segments, $query, $body),
                'customerpayments' => $this->payments($method, $segments, $query, $body),
                'creditnotes' => $this->creditNotes($method, $segments, $query, $body),
            };
        } catch (FakeRejection $rejection) {
            return $rejection->response;
        }
    }

    // ---- Auth ---------------------------------------------------------------------------

    private function token(string $dc, array $headers): ?array
    {
        $header = $headers['authorization'] ?? '';

        if (!str_starts_with($header, 'Zoho-oauthtoken ')) {
            return null;
        }

        $row = $this->fake->state()->accessTokens[substr($header, strlen('Zoho-oauthtoken '))] ?? null;

        if ($row === null || $row['dc'] !== $dc || $row['expires_at'] <= $this->fake->now()->getTimestamp()) {
            return null;
        }

        return $row;
    }

    private static function operation(string $method, array $segments): string
    {
        return match ($method) {
            'GET' => 'READ',
            'PUT' => 'UPDATE',
            'DELETE' => 'DELETE',
            default => in_array('status', $segments, true) ? 'UPDATE' : 'CREATE',
        };
    }

    /** @param list<string> $scopes */
    private static function scopeAllows(array $scopes, string $module, string $operation): bool
    {
        $wanted = array_map('strtolower', ['ZohoBooks.fullaccess.all', "ZohoBooks.{$module}.ALL", "ZohoBooks.{$module}.{$operation}"]);

        return array_intersect($wanted, array_map('strtolower', $scopes)) !== [];
    }

    // ---- Organizations and settings -----------------------------------------------------

    private function organizations(string $method, string $dc, array $segments): FakeResponse
    {
        if ($method !== 'GET' || count($segments) > 2) {
            return self::invalidUrl();
        }

        $visible = array_filter($this->fake->state()->organizations, static fn (array $o) => $o['dc'] === $dc);

        if (isset($segments[1])) {
            $organization = $visible[$segments[1]]['organization'] ?? throw self::notFound('Organization');

            // As Zoho answers: only the list has the country code, the details name the country in the address.
            $country = $organization['country'] ?? null;
            unset($organization['country'], $organization['country_code']);

            return self::ok(['organization' => $organization + ['address' => ['country' => $country]]]);
        }

        return self::ok(['organizations' => array_values(array_column($visible, 'organization'))]);
    }

    private function settings(string $method, array $segments): FakeResponse
    {
        $collection = $segments[1] ?? '';

        if ($method === 'GET' && $collection === 'taxexemptions' && count($segments) === 2) {
            // Tax exemptions exist in the US edition only (verified); the refusal's shape is to verify.
            if (($this->org()['organization']['country_code'] ?? '') !== 'US') {
                return self::error(400, FakeErrors::EDITION, 'This feature is not available for your organization.');
            }

            return self::ok(['tax_exemptions' => array_values($this->org()['tax_exemptions'] ?? [])]);
        }

        if ($method !== 'GET' || !in_array($collection, ['taxes', 'currencies'], true) || count($segments) > 3) {
            return self::invalidUrl();
        }

        $records = $this->org()[$collection];

        if (isset($segments[2])) {
            $record = $records[$segments[2]] ?? throw self::notFound($collection === 'taxes' ? 'Tax' : 'Currency');

            return self::ok([$collection === 'taxes' ? 'tax' : 'currency' => $record]);
        }

        return self::ok([$collection => array_values($records)]);
    }

    private function chartOfAccounts(string $method, array $segments, array $query): FakeResponse
    {
        if ($method !== 'GET' || count($segments) > 1) {
            return self::invalidUrl();
        }

        return $this->page(array_values($this->org()['accounts'] ?? []), $query, 'chartofaccounts', 'Chart of Accounts');
    }

    // ---- Contacts -----------------------------------------------------------------------

    private function contacts(string $method, array $segments, array $query, array $body): FakeResponse
    {
        $org = &$this->org();
        $id = $segments[1] ?? null;

        if (count($segments) > 2) {
            return self::invalidUrl();
        }

        if ($id === null) {
            return match ($method) {
                'GET' => $this->page($this->filter($org['contacts'], $query, ['email' => 'ci', 'contact_name' => 'ci', 'contact_type' => 'exact']), $query, 'contacts', 'Contacts'),
                'POST' => $this->saveContact($body, null),
                default => self::invalidUrl(),
            };
        }

        $contact = $org['contacts'][$id] ?? throw self::notFound('Contact');

        return match ($method) {
            'GET' => self::ok(['contact' => $contact]),
            'PUT' => $this->saveContact($body, $id),
            default => self::invalidUrl(),
        };
    }

    private function saveContact(array $body, ?string $id): FakeResponse
    {
        $org = &$this->org();
        $existing = $id !== null ? $org['contacts'][$id] : null;
        $merged = array_replace($existing ?? [], $body);
        $name = trim((string) ($merged['contact_name'] ?? ''));

        if ($name === '') {
            throw self::invalid('contact_name');
        }

        foreach ($org['contacts'] as $other) {
            if ($other['contact_id'] !== $id && strcasecmp($other['contact_name'], $name) === 0) {
                throw self::fail(400, FakeErrors::DUPLICATE_NAME, 'The contact name already exists.');
            }
        }

        $currency = $this->currency($merged['currency_id'] ?? null);
        $persons = is_array($merged['contact_persons'] ?? null) ? $merged['contact_persons'] : [];
        $primary = array_values(array_filter($persons, static fn ($p) => is_array($p) && !empty($p['is_primary_contact'])))[0] ?? ($persons[0] ?? []);
        $now = $this->time();

        $contact = array_replace($merged, [
            'contact_id' => $id ?? $this->fake->nextId(),
            'contact_name' => $name,
            'contact_type' => (string) ($merged['contact_type'] ?? 'customer'),
            'customer_sub_type' => (string) ($merged['customer_sub_type'] ?? 'business'),
            'currency_id' => $currency['currency_id'],
            'currency_code' => $currency['currency_code'],
            'email' => (string) ($primary['email'] ?? $merged['email'] ?? ''),
            'status' => (string) ($merged['status'] ?? 'active'),
            'created_time' => $existing['created_time'] ?? $now,
            'last_modified_time' => $now,
        ]);
        $org['contacts'][$contact['contact_id']] = $contact;

        return $id !== null
            ? self::ok(['contact' => $contact], 'Contact information has been saved.')
            : self::created(['contact' => $contact], 'The contact has been added.');
    }

    // ---- Items --------------------------------------------------------------------------

    private function items(string $method, array $segments, array $query, array $body): FakeResponse
    {
        $org = &$this->org();
        $id = $segments[1] ?? null;

        if (count($segments) > 2) {
            return self::invalidUrl();
        }

        if ($id === null) {
            return match ($method) {
                'GET' => $this->page($this->filter($org['items'], $query, ['sku' => 'exact', 'name' => 'ci']), $query, 'items', 'Items'),
                'POST' => $this->saveItem($body, null),
                default => self::invalidUrl(),
            };
        }

        $item = $org['items'][$id] ?? throw self::notFound('Item');

        return match ($method) {
            'GET' => self::ok(['item' => $item]),
            'PUT' => $this->saveItem($body, $id),
            default => self::invalidUrl(),
        };
    }

    private function saveItem(array $body, ?string $id): FakeResponse
    {
        $org = &$this->org();
        $existing = $id !== null ? $org['items'][$id] : null;
        $merged = array_replace($existing ?? [], $body);
        $name = trim((string) ($merged['name'] ?? ''));
        $sku = trim((string) ($merged['sku'] ?? ''));
        $type = (string) ($merged['product_type'] ?? 'goods');

        if ($name === '' || mb_strlen($name) > 100) {
            throw self::invalid('name');
        }

        if (!in_array($type, ['goods', 'service', 'digital_service'], true)) {
            throw self::invalid('product_type');
        }

        if ($sku !== '') {
            foreach ($org['items'] as $other) {
                if ($other['item_id'] !== $id && ($other['sku'] ?? '') === $sku) {
                    throw self::fail(400, FakeErrors::DUPLICATE_NAME, 'The SKU already exists.');
                }
            }
        }

        $tax = $this->tax($merged['tax_id'] ?? null);
        $now = $this->time();

        $item = array_replace($merged, [
            'item_id' => $id ?? $this->fake->nextId(),
            'name' => $name,
            'sku' => $sku,
            'rate' => round((float) ($merged['rate'] ?? 0), 2),
            'product_type' => $type,
            'item_type' => (string) ($merged['item_type'] ?? 'sales'),
            'tax_id' => $tax['tax_id'] ?? '',
            'tax_name' => $tax['tax_name'] ?? '',
            'tax_percentage' => isset($tax) ? (float) $tax['tax_percentage'] : 0.0,
            'status' => (string) ($merged['status'] ?? 'active'),
            'created_time' => $existing['created_time'] ?? $now,
            'last_modified_time' => $now,
        ]);
        $org['items'][$item['item_id']] = $item;

        return $id !== null
            ? self::ok(['item' => $item], 'The item details have been updated.')
            : self::created(['item' => $item], 'The item has been added.');
    }

    // ---- Invoices -----------------------------------------------------------------------

    private function invoices(string $method, array $segments, array $query, array $body): FakeResponse
    {
        $org = &$this->org();
        $id = $segments[1] ?? null;

        if ($id === 'templates') {
            return $method === 'GET' && count($segments) === 2 ? self::ok(['templates' => array_values($org['templates'] ?? [])]) : self::invalidUrl();
        }

        if ($id === null) {
            return match ($method) {
                'GET' => $this->page($this->filter($org['invoices'], $query, [
                    'status' => 'status', 'reference_number' => 'exact', 'customer_id' => 'exact', 'invoice_number' => 'exact',
                ]), $query, 'invoices', 'Invoices'),
                'POST' => $this->saveInvoice($body, $query, null),
                default => self::invalidUrl(),
            };
        }

        $invoice = $org['invoices'][$id] ?? throw self::notFound('Invoice');

        if (count($segments) === 2) {
            return match ($method) {
                'GET' => ($query['accept'] ?? 'json') === 'pdf'
                    ? new FakeResponse(200, "%PDF-1.4\n% FakeZohoBooks invoice {$invoice['invoice_number']} balance {$invoice['balance']}\n%%EOF\n", ['Content-Type' => 'application/pdf'])
                    : self::ok(['invoice' => $invoice]),
                'PUT' => $this->saveInvoice($body, $query, $id),
                'DELETE' => $this->deleteInvoice($id),
                default => self::invalidUrl(),
            };
        }

        if ($method === 'POST' && count($segments) === 4 && $segments[2] === 'status') {
            return $this->invoiceStatus($id, $segments[3]);
        }

        if ($method === 'GET' && count($segments) === 3 && $segments[2] === 'payments') {
            return $this->invoicePayments($id);
        }

        // Emailing a draft marks it as sent (to verify).
        if ($method === 'POST' && count($segments) === 3 && $segments[2] === 'email') {
            if (($body['to_mail_ids'] ?? []) === []) {
                throw self::invalid('to_mail_ids');
            }

            $this->invoiceStatus($id, 'sent');
            $org['invoices'][$id]['is_emailed'] = true;

            return self::ok([], 'Your invoice has been sent.');
        }

        return self::invalidUrl();
    }

    private function saveInvoice(array $body, array $query, ?string $id): FakeResponse
    {
        $org = &$this->org();
        $existing = $id !== null ? $org['invoices'][$id] : null;

        if ($existing !== null && in_array($existing['status'], ['void', 'paid'], true)) {
            throw self::fail(400, FakeErrors::INVALID_STATE, "A {$existing['status']} invoice cannot be edited.");
        }

        $merged = array_replace($existing ?? [], $body);
        $customer = $org['contacts'][(string) ($merged['customer_id'] ?? '')] ?? throw self::invalid('customer_id');
        $inclusive = (bool) ($merged['is_inclusive_tax'] ?? false);
        $document = $this->lines($merged['line_items'] ?? null, $inclusive);
        $number = $this->documentNumber('invoices', 'invoice_number', 'invoice', 'INV-%06d', $body, $query, $existing, $id);
        $date = (string) ($merged['date'] ?? $this->fake->now()->format('Y-m-d'));
        $terms = (int) ($merged['payment_terms'] ?? 0);
        $shipping = round((float) ($merged['shipping_charge'] ?? 0), 2);
        $adjustment = round((float) ($merged['adjustment'] ?? 0), 2);
        $total = round($document['sub_total'] + ($inclusive ? 0 : $document['tax_total']) + $shipping + $adjustment, 2);
        $paid = (float) ($existing['payment_made'] ?? 0);
        $credits = (float) ($existing['credits_applied'] ?? 0);
        $now = $this->time();

        $invoice = array_replace($merged, [
            'invoice_id' => $id ?? $this->fake->nextId(),
            'invoice_number' => $number,
            'reference_number' => (string) ($merged['reference_number'] ?? ''),
            'customer_id' => $customer['contact_id'],
            'customer_name' => $customer['contact_name'],
            'currency_id' => $customer['currency_id'],
            'currency_code' => $customer['currency_code'],
            'exchange_rate' => (float) ($merged['exchange_rate'] ?? $this->org()['currencies'][$customer['currency_id']]['exchange_rate'] ?? 1.0),
            'date' => $date,
            'due_date' => (string) ($merged['due_date'] ?? (new \DateTimeImmutable($date))->modify("+{$terms} days")->format('Y-m-d')),
            'payment_terms' => $terms,
            'status' => $existing['status'] ?? 'draft',
            'is_inclusive_tax' => $inclusive,
            'line_items' => $document['lines'],
            'taxes' => $document['taxes'],
            'sub_total' => $document['sub_total'],
            'tax_total' => $document['tax_total'],
            'shipping_charge' => $shipping,
            'adjustment' => $adjustment,
            'total' => $total,
            'payment_made' => $paid,
            'credits_applied' => $credits,
            'balance' => round($total - $paid - $credits, 2),
            'created_time' => $existing['created_time'] ?? $now,
            'last_modified_time' => $now,
        ]);
        $org['invoices'][$invoice['invoice_id']] = self::withInvoiceStatus($invoice);

        return $id !== null
            ? self::ok(['invoice' => $org['invoices'][$id]], 'Invoice information has been updated.')
            : self::created(['invoice' => $org['invoices'][$invoice['invoice_id']]], 'The invoice has been created.');
    }

    /** One row for each application of a payment to the invoice. */
    private function invoicePayments(string $id): FakeResponse
    {
        $rows = [];

        foreach ($this->org()['customerpayments'] as $payment) {
            foreach ($payment['invoices'] as $at => $row) {
                if ($row['invoice_id'] === $id) {
                    $rows[] = ['payment_id' => $payment['payment_id'], 'payment_number' => $payment['payment_number'], 'invoice_id' => $id, 'invoice_payment_id' => $payment['payment_id'] . $at,
                        'payment_mode' => $payment['payment_mode'], 'description' => (string) ($payment['description'] ?? ''), 'date' => $payment['date'], 'reference_number' => $payment['reference_number'],
                        'amount' => $row['amount_applied'], 'tax_amount_withheld' => 0.0, 'is_single_invoice_payment' => count($payment['invoices']) === 1];
                }
            }
        }

        return self::ok(['payments' => $rows]);
    }

    private function deleteInvoice(string $id): FakeResponse
    {
        $org = &$this->org();
        $invoice = $org['invoices'][$id];

        if ($invoice['payment_made'] > 0 || $invoice['credits_applied'] > 0) {
            throw self::fail(400, FakeErrors::INVALID_STATE, 'An invoice with payments or credits cannot be deleted.');
        }

        unset($org['invoices'][$id]);

        return self::ok([], 'The invoice has been deleted.');
    }

    private function invoiceStatus(string $id, string $status): FakeResponse
    {
        $org = &$this->org();
        $invoice = &$org['invoices'][$id];

        switch ($status) {
            case 'sent':
                if ($invoice['status'] === 'void') {
                    throw self::fail(400, FakeErrors::INVALID_STATE, 'A void invoice cannot be marked as sent.');
                }

                if ($invoice['status'] === 'draft') {
                    $invoice['status'] = 'sent';
                    $invoice = self::withInvoiceStatus($invoice);
                }

                if ($this->fake->markingSetsEmailed) {
                    $invoice['is_emailed'] = true;
                }

                $message = 'Invoice status has been changed to Sent.';
                break;
            case 'void':
                if ($invoice['payment_made'] > 0 || $invoice['credits_applied'] > 0) {
                    throw self::fail(400, FakeErrors::INVALID_STATE, 'An invoice with payments or credits applied cannot be voided.');
                }

                $invoice['status'] = 'void';
                $invoice['balance'] = 0.0;
                $message = 'Invoice status has been changed to Void.';
                break;
            case 'draft':
                if ($invoice['status'] !== 'void') {
                    throw self::fail(400, FakeErrors::INVALID_STATE, 'Only a void invoice can be converted to draft.');
                }

                $invoice['status'] = 'draft';
                $invoice['balance'] = $invoice['total'];
                $message = 'Invoice status has been changed to Draft.';
                break;
            default:
                return self::invalidUrl();
        }

        $invoice['last_modified_time'] = $this->time();

        return self::ok([], $message);
    }

    /** Status after money moved; draft and void stay as they are. */
    private static function withInvoiceStatus(array $invoice): array
    {
        if (in_array($invoice['status'], ['draft', 'void'], true)) {
            return $invoice;
        }

        $invoice['status'] = match (true) {
            $invoice['balance'] <= self::EPSILON => 'paid',
            $invoice['payment_made'] + $invoice['credits_applied'] > 0 => 'partially_paid',
            default => 'sent',
        };

        return $invoice;
    }

    // ---- Customer payments --------------------------------------------------------------

    private function payments(string $method, array $segments, array $query, array $body): FakeResponse
    {
        $org = &$this->org();
        $id = $segments[1] ?? null;

        if (count($segments) > 2) {
            return self::invalidUrl();
        }

        if ($id === null) {
            return match ($method) {
                'GET' => $this->page(array_map(fn (array $row) => $this->fake->listDescriptions ? $row : array_diff_key($row, ['description' => true]),
                    $this->filter($org['customerpayments'], $query, ['customer_id' => 'exact', 'reference_number' => 'exact'])), $query, 'customerpayments', 'Customer Payments'),
                'POST' => $this->createPayment($body),
                default => self::invalidUrl(),
            };
        }

        $payment = $org['customerpayments'][$id] ?? throw self::notFound('Payment');

        return match ($method) {
            'GET' => self::ok(['payment' => $payment]),
            'DELETE' => $this->deletePayment($id),
            default => self::invalidUrl(),
        };
    }

    private function createPayment(array $body): FakeResponse
    {
        $org = &$this->org();
        $customer = $org['contacts'][(string) ($body['customer_id'] ?? '')] ?? throw self::invalid('customer_id');
        $amount = round((float) ($body['amount'] ?? 0), 2);

        if ($amount <= 0) {
            throw self::invalid('amount');
        }

        if (trim((string) ($body['payment_mode'] ?? '')) === '') {
            throw self::invalid('payment_mode');
        }

        if (isset($body['account_id']) && !isset($org['accounts'][(string) $body['account_id']])) {
            throw self::invalid('account_id');
        }

        $applications = $this->applications($body['invoices'] ?? [], $customer['contact_id'], 'Payments');
        $applied = round(array_sum(array_column($applications, 'amount_applied')), 2);

        if ($applied > $amount + self::EPSILON) {
            throw self::invalid('amount');
        }

        foreach ($applications as $row) {
            $this->moveMoney($row['invoice_id'], 'payment_made', $row['amount_applied']);
        }

        $now = $this->time();
        $payment = array_replace($body, [
            'payment_id' => $this->fake->nextId(),
            'payment_number' => (string) ++$org['numbers']['payment'],
            'customer_id' => $customer['contact_id'],
            'customer_name' => $customer['contact_name'],
            'payment_mode' => (string) $body['payment_mode'],
            'amount' => $amount,
            'unused_amount' => round($amount - $applied, 2),
            'date' => (string) ($body['date'] ?? $this->fake->now()->format('Y-m-d')),
            'reference_number' => (string) ($body['reference_number'] ?? ''),
            'currency_code' => $customer['currency_code'],
            'invoices' => $applications,
            'status' => 'success',
            'description' => (string) ($body['description'] ?? ''),
            'created_time' => $now,
            'last_modified_time' => $now,
        ]);
        $org['customerpayments'][$payment['payment_id']] = $payment;

        return self::created(['payment' => $payment], 'The payment has been created.');
    }

    private function deletePayment(string $id): FakeResponse
    {
        $org = &$this->org();

        foreach ($org['customerpayments'][$id]['invoices'] as $row) {
            if (isset($org['invoices'][$row['invoice_id']])) {
                $this->moveMoney($row['invoice_id'], 'payment_made', -$row['amount_applied']);
            }
        }

        unset($org['customerpayments'][$id]);

        return self::ok([], 'The payment has been deleted.');
    }

    // ---- Credit notes -------------------------------------------------------------------

    private function creditNotes(string $method, array $segments, array $query, array $body): FakeResponse
    {
        $org = &$this->org();
        $id = $segments[1] ?? null;

        if ($id === null) {
            return match ($method) {
                'GET' => $this->page($this->filter($org['creditnotes'], $query, [
                    'customer_id' => 'exact', 'reference_number' => 'exact', 'status' => 'exact', 'creditnote_number' => 'exact',
                ]), $query, 'creditnotes', 'Credit Notes'),
                'POST' => $this->createCreditNote($body, $query),
                default => self::invalidUrl(),
            };
        }

        $creditNote = $org['creditnotes'][$id] ?? throw self::notFound('Credit note');
        $action = $segments[2] ?? null;

        return match (true) {
            count($segments) === 2 && $method === 'GET' => self::ok(['creditnote' => $creditNote]),
            count($segments) === 3 && $method === 'POST' && $action === 'invoices' => $this->applyCredit($id, $body),
            count($segments) === 3 && $method === 'POST' && $action === 'refunds' => $this->refundCredit($id, $body),
            count($segments) === 3 && $method === 'GET' && $action === 'refunds' => self::ok(['creditnote_refunds' => array_values(array_filter(
                $org['creditnote_refunds'],
                static fn (array $r) => $r['creditnote_id'] === $id,
            ))]),
            count($segments) === 4 && $method === 'POST' && $action === 'status' => $this->creditNoteStatus($id, $segments[3]),
            default => self::invalidUrl(),
        };
    }

    private function createCreditNote(array $body, array $query): FakeResponse
    {
        $org = &$this->org();
        $customer = $org['contacts'][(string) ($body['customer_id'] ?? '')] ?? throw self::invalid('customer_id');

        if (isset($body['invoice_id']) && ($org['invoices'][(string) $body['invoice_id']]['customer_id'] ?? null) !== $customer['contact_id']) {
            throw self::invalid('invoice_id');
        }

        $inclusive = (bool) ($body['is_inclusive_tax'] ?? false);
        $document = $this->lines($body['line_items'] ?? null, $inclusive);
        $number = $this->documentNumber('creditnotes', 'creditnote_number', 'creditnote', 'CN-%05d', $body, $query, null, null);
        $total = round($document['sub_total'] + ($inclusive ? 0 : $document['tax_total']), 2);
        $now = $this->time();

        $creditNote = array_replace($body, [
            'creditnote_id' => $this->fake->nextId(),
            'creditnote_number' => $number,
            'reference_number' => (string) ($body['reference_number'] ?? ''),
            'customer_id' => $customer['contact_id'],
            'customer_name' => $customer['contact_name'],
            'currency_id' => $customer['currency_id'],
            'currency_code' => $customer['currency_code'],
            'date' => (string) ($body['date'] ?? $this->fake->now()->format('Y-m-d')),
            'status' => 'open',
            'is_inclusive_tax' => $inclusive,
            'line_items' => $document['lines'],
            'taxes' => $document['taxes'],
            'sub_total' => $document['sub_total'],
            'tax_total' => $document['tax_total'],
            'total' => $total,
            'balance' => $total,
            'invoices_credited' => [],
            'created_time' => $now,
            'last_modified_time' => $now,
        ]);
        $org['creditnotes'][$creditNote['creditnote_id']] = $creditNote;

        return self::created(['creditnote' => $creditNote], 'The credit note has been created.');
    }

    private function applyCredit(string $id, array $body): FakeResponse
    {
        $org = &$this->org();
        $creditNote = &$org['creditnotes'][$id];

        if ($creditNote['status'] !== 'open') {
            throw self::fail(400, FakeErrors::INVALID_STATE, 'Credits can be applied from an open credit note only.');
        }

        $applications = $this->applications($body['invoices'] ?? [], $creditNote['customer_id'], 'Credits');
        $applied = round(array_sum(array_column($applications, 'amount_applied')), 2);

        if ($applications === [] || $applied > $creditNote['balance'] + self::EPSILON) {
            throw self::invalid('amount_applied');
        }

        foreach ($applications as $row) {
            $this->moveMoney($row['invoice_id'], 'credits_applied', $row['amount_applied']);
            $creditNote['invoices_credited'][] = $row;
        }

        $this->lowerCredit($creditNote, $applied);

        return self::ok(['apply_to_invoices' => ['invoices' => $applications]], 'Credits have been applied to the invoice(s).');
    }

    private function refundCredit(string $id, array $body): FakeResponse
    {
        $org = &$this->org();
        $creditNote = &$org['creditnotes'][$id];
        $amount = round((float) ($body['amount'] ?? 0), 2);

        if ($creditNote['status'] !== 'open') {
            throw self::fail(400, FakeErrors::INVALID_STATE, 'Only an open credit note can be refunded.');
        }

        if ($amount <= 0 || $amount > $creditNote['balance'] + self::EPSILON) {
            throw self::invalid('amount');
        }

        $refund = array_replace($body, [
            'creditnote_refund_id' => $this->fake->nextId(),
            'creditnote_id' => $id,
            'date' => (string) ($body['date'] ?? $this->fake->now()->format('Y-m-d')),
            'amount' => $amount,
            'refund_mode' => (string) ($body['refund_mode'] ?? ''),
            'reference_number' => (string) ($body['reference_number'] ?? ''),
        ]);
        $org['creditnote_refunds'][$refund['creditnote_refund_id']] = $refund;
        $this->lowerCredit($creditNote, $amount);

        return self::created(['creditnote_refund' => $refund], 'The refund information for this Credit Note has been saved.');
    }

    private function creditNoteStatus(string $id, string $status): FakeResponse
    {
        $org = &$this->org();
        $creditNote = &$org['creditnotes'][$id];
        $used = round($creditNote['total'] - $creditNote['balance'], 2) > 0;

        switch ($status) {
            case 'void':
                if ($used) {
                    throw self::fail(400, FakeErrors::INVALID_STATE, 'A credit note with credits applied or refunded cannot be voided.');
                }

                $creditNote['status'] = 'void';
                $creditNote['balance'] = 0.0;
                break;
            case 'open':
                if ($creditNote['status'] !== 'draft') {
                    throw self::fail(400, FakeErrors::INVALID_STATE, 'Only a draft credit note can be opened.');
                }

                $creditNote['status'] = 'open';
                break;
            case 'draft':
                if ($creditNote['status'] !== 'open' || $used) {
                    throw self::fail(400, FakeErrors::INVALID_STATE, 'Only an unused open credit note can be converted to draft.');
                }

                $creditNote['status'] = 'draft';
                break;
            default:
                return self::invalidUrl();
        }

        $creditNote['last_modified_time'] = $this->time();

        return self::ok([], 'Credit note status has been changed to ' . ucfirst($status) . '.');
    }

    private function lowerCredit(array &$creditNote, float $amount): void
    {
        $creditNote['balance'] = round($creditNote['balance'] - $amount, 2);

        if ($creditNote['balance'] <= self::EPSILON) {
            $creditNote['balance'] = 0.0;
            $creditNote['status'] = 'closed';
        }

        $creditNote['last_modified_time'] = $this->time();
    }

    // ---- Shared document rules ----------------------------------------------------------

    /**
     * Validated `invoices[{invoice_id, amount_applied}]` of one customer; nothing is applied yet.
     *
     * @return list<array{invoice_id: string, invoice_number: string, amount_applied: float}>
     */
    private function applications(mixed $rows, string $customerId, string $what): array
    {
        $org = $this->org();
        $applications = [];
        // Running total per invoice: several rows for one invoice share its balance.
        $applied = [];

        foreach (is_array($rows) ? $rows : [] as $row) {
            $invoice = $org['invoices'][(string) ($row['invoice_id'] ?? '')] ?? throw self::invalid('invoice_id');

            if ($invoice['customer_id'] !== $customerId) {
                throw self::invalid('invoice_id');
            }

            if (in_array($invoice['status'], ['draft', 'void'], true)) {
                throw self::fail(400, FakeErrors::INVALID_STATE, "{$what} cannot be applied to a {$invoice['status']} invoice.");
            }

            $amount = round((float) ($row['amount_applied'] ?? 0), 2);
            $total = round(($applied[$invoice['invoice_id']] ?? 0.0) + $amount, 2);

            if ($amount <= 0 || $total > $invoice['balance'] + self::EPSILON) {
                throw self::invalid('amount_applied');
            }

            $applied[$invoice['invoice_id']] = $total;

            $applications[] = ['invoice_id' => $invoice['invoice_id'], 'invoice_number' => $invoice['invoice_number'], 'amount_applied' => $amount];
        }

        return $applications;
    }

    private function moveMoney(string $invoiceId, string $field, float $amount): void
    {
        $org = &$this->org();
        $invoice = $org['invoices'][$invoiceId];
        $invoice[$field] = round($invoice[$field] + $amount, 2);
        $invoice['balance'] = round($invoice['balance'] - $amount, 2);
        $invoice['last_modified_time'] = $this->time();
        $org['invoices'][$invoiceId] = self::withInvoiceStatus($invoice);
    }

    /** @return array{lines: list<array>, taxes: list<array>, sub_total: float, tax_total: float} */
    private function lines(mixed $input, bool $inclusive): array
    {
        if (!is_array($input) || $input === []) {
            throw self::invalid('line_items');
        }

        $org = $this->org();
        $lines = [];
        $taxes = [];
        $subTotal = 0.0;
        $taxTotal = 0.0;

        foreach (array_values($input) as $i => $line) {
            if (!is_array($line)) {
                throw self::invalid('line_items');
            }

            $item = null;

            if (($line['item_id'] ?? '') !== '') {
                $item = $org['items'][(string) $line['item_id']] ?? throw self::invalid('item_id');
            }

            $name = trim((string) ($line['name'] ?? $item['name'] ?? ''));
            $quantity = (float) ($line['quantity'] ?? 1);

            if ($name === '') {
                throw self::invalid('name');
            }

            if ($quantity <= 0) {
                throw self::invalid('quantity');
            }

            $rate = round((float) ($line['rate'] ?? $item['rate'] ?? 0), 2);
            $tax = $this->tax($line['tax_id'] ?? $item['tax_id'] ?? null);
            $percentage = isset($tax) ? (float) $tax['tax_percentage'] : 0.0;
            $itemTotal = round($rate * $quantity - (float) ($line['discount'] ?? 0), 2);
            $taxAmount = $inclusive
                ? round($itemTotal - $itemTotal / (1 + $percentage / 100), 2)
                : round($itemTotal * $percentage / 100, 2);

            $lines[] = array_replace($line, [
                'line_item_id' => (string) ($line['line_item_id'] ?? $this->fake->nextId()),
                'item_id' => $item['item_id'] ?? '',
                'name' => $name,
                'rate' => $rate,
                'quantity' => $quantity,
                'tax_id' => $tax['tax_id'] ?? '',
                'tax_name' => $tax['tax_name'] ?? '',
                'tax_percentage' => $percentage,
                'item_total' => $itemTotal,
                'item_order' => (int) ($line['item_order'] ?? $i + 1),
                'product_type' => (string) ($line['product_type'] ?? $item['product_type'] ?? 'goods'),
            ]);

            if (isset($tax)) {
                $taxes[$tax['tax_id']] ??= ['tax_id' => $tax['tax_id'], 'tax_name' => $tax['tax_name'], 'tax_amount' => 0.0];
                $taxes[$tax['tax_id']]['tax_amount'] = round($taxes[$tax['tax_id']]['tax_amount'] + $taxAmount, 2);
            }

            $subTotal += $itemTotal;
            $taxTotal += $taxAmount;
        }

        return ['lines' => $lines, 'taxes' => array_values($taxes), 'sub_total' => round($subTotal, 2), 'tax_total' => round($taxTotal, 2)];
    }

    /**
     * Auto number, or the caller's with `ignore_auto_number_generation=true`; unique per org. An
     * auto number a manual document already took is refused and the series does not advance (to verify).
     */
    private function documentNumber(string $collection, string $field, string $counter, string $format, array $body, array $query, ?array $existing, ?string $id): string
    {
        $org = &$this->org();
        $manual = filter_var($query['ignore_auto_number_generation'] ?? false, FILTER_VALIDATE_BOOLEAN);

        if ($manual) {
            $number = trim((string) ($body[$field] ?? ''));

            if ($number === '') {
                throw self::invalid($field);
            }
        } elseif ($existing !== null) {
            return $existing[$field];
        }

        if (!$manual) {
            $number = sprintf($format, $org['numbers'][$counter] + 1);
        }

        foreach ($org[$collection] as $otherId => $other) {
            if ((string) $otherId !== $id && $other[$field] === $number) {
                throw self::fail(400, FakeErrors::DUPLICATE_NUMBER, 'This number has already been used.');
            }
        }

        if (!$manual) {
            $org['numbers'][$counter]++;
        }

        return $number;
    }

    private function currency(mixed $id): array
    {
        $currencies = $this->org()['currencies'];

        if ($id === null || $id === '') {
            foreach ($currencies as $currency) {
                if (!empty($currency['is_base_currency'])) {
                    return $currency;
                }
            }
        }

        return $currencies[(string) $id] ?? throw self::invalid('currency_id');
    }

    private function tax(mixed $id): ?array
    {
        if ($id === null || $id === '') {
            return null;
        }

        return $this->org()['taxes'][(string) $id] ?? throw self::invalid('tax_id');
    }

    // ---- Lists --------------------------------------------------------------------------

    /**
     * @param array<string, 'exact'|'ci'|'status'> $fields filters this resource understands
     * @return list<array>
     */
    private function filter(array $records, array $query, array $fields): array
    {
        $since = isset($query['last_modified_time']) ? strtotime((string) $query['last_modified_time']) : false;

        return array_values(array_filter($records, static function (array $record) use ($query, $fields, $since): bool {
            foreach ($fields as $field => $mode) {
                if (!isset($query[$field]) || $query[$field] === '') {
                    continue;
                }

                $wanted = (string) $query[$field];
                $actual = (string) ($record[$field] ?? '');
                $match = match ($mode) {
                    'ci' => strcasecmp($wanted, $actual) === 0,
                    'status' => $wanted === 'unpaid' ? in_array($actual, ['sent', 'partially_paid', 'overdue', 'viewed'], true) : $wanted === $actual,
                    default => $wanted === $actual,
                };

                if (!$match) {
                    return false;
                }
            }

            return $since === false || strtotime((string) $record['last_modified_time']) >= $since;
        }));
    }

    private function page(array $records, array $query, string $key, string $report): FakeResponse
    {
        $page = max(1, (int) ($query['page'] ?? 1));
        $perPage = min(200, max(1, (int) ($query['per_page'] ?? 200)));
        $column = in_array($query['sort_column'] ?? '', ['created_time', 'last_modified_time', 'date'], true) ? $query['sort_column'] : 'created_time';
        $order = strtoupper((string) ($query['sort_order'] ?? 'D')) === 'A' ? 'A' : 'D';

        // Stable: ties keep creation order.
        $indexed = array_map(null, array_keys($records), $records);
        usort($indexed, static function (array $a, array $b) use ($column, $order): int {
            $cmp = [strtotime((string) ($a[1][$column] ?? '')), $a[0]] <=> [strtotime((string) ($b[1][$column] ?? '')), $b[0]];

            return $order === 'A' ? $cmp : -$cmp;
        });
        $sorted = array_column($indexed, 1);

        return self::ok([
            $key => array_slice($sorted, ($page - 1) * $perPage, $perPage),
            'page_context' => [
                'page' => $page,
                'per_page' => $perPage,
                'has_more_page' => count($sorted) > $page * $perPage,
                'report_name' => $report,
                'sort_column' => $column,
                'sort_order' => $order,
            ],
        ]);
    }

    // ---- Answers ------------------------------------------------------------------------

    private function &org(): array
    {
        $state = $this->fake->state();

        return $state->organizations[$this->orgId];
    }

    private function time(): string
    {
        return $this->fake->now()->format('Y-m-d\TH:i:sO');
    }

    private static function ok(array $data, string $message = 'success'): FakeResponse
    {
        return FakeResponse::json(200, ['code' => 0, 'message' => $message] + $data);
    }

    private static function created(array $data, string $message): FakeResponse
    {
        return FakeResponse::json(201, ['code' => 0, 'message' => $message] + $data);
    }

    private static function error(int $status, int $code, string $message): FakeResponse
    {
        return FakeResponse::json($status, ['code' => $code, 'message' => $message]);
    }

    private static function fail(int $status, int $code, string $message): FakeRejection
    {
        return new FakeRejection(self::error($status, $code, $message));
    }

    private static function invalid(string $field): FakeRejection
    {
        return self::fail(400, FakeErrors::VALIDATION, "Invalid value passed for {$field}");
    }

    private static function notFound(string $what): FakeRejection
    {
        return self::fail(404, FakeErrors::NOT_FOUND, "{$what} does not exist.");
    }

    private static function invalidUrl(): FakeResponse
    {
        return self::error(404, FakeErrors::INVALID_URL, 'Invalid URL Passed');
    }
}
