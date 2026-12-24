# Legal basis

Back to the [README](../README.md). The rules in aZoho that come from a law. They are no legal or tax advice: your accountant decides.

## LB-VOUCHER-SPV: single-purpose voucher

- **Jurisdiction:** SK, transposing EU law
- **Act:** Zákon č. 222/2004 Z. z. o dani z pridanej hodnoty, § 9a ods. 1 písm. b) and § 9a ods. 2
- **Summary:** the place of supply and the tax of a single-purpose voucher are known when it is issued. Its sale is the supply itself,
  so handing over the goods or services for it is not taxed again.
- **Version relied on:** text in force on 2026-01-01
- **Checked:** 2026-12-23, against aFina's entry only: **unverified**. The summary follows the entry of the same id in aFina's legal basis, which rests on aVoucher's reading
  of the act on 2026-12-22; aZoho did not read the act. That the untaxed part is shown as two lines of the invoice is aZoho's own choice, also unverified.
- **Source:** https://static.slov-lex.sk/static/SK/ZZ/2004/222/20260101.print.html
- **Used in:** `Vouchers\VoucherLines` (`single_purpose_use`); [Gift cards used to pay](payments.md#gift-cards-used-to-pay)

## LB-VOUCHER-MPV: multi-purpose voucher

- **Jurisdiction:** SK, transposing EU law
- **Act:** Zákon č. 222/2004 Z. z. o dani z pridanej hodnoty, § 9a ods. 1 písm. c) and § 9a ods. 5
- **Summary:** any other voucher. Its sale is not taxed; the supply is taxed when the voucher is redeemed.
- **Version relied on:** text in force on 2026-01-01
- **Checked:** 2026-12-23, against aFina's entry only: **unverified**, as LB-VOUCHER-SPV
- **Source:** https://static.slov-lex.sk/static/SK/ZZ/2004/222/20260101.print.html
- **Used in:** `Payments\PaymentExporter::account()` and the invoice, which stays taxed as usual

A promotional card follows no rule here: it is treated as a reduction of the price, and how that changes the tax is for your accountant
(**unverified**). Rules of other countries are not covered.
