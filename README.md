# Paymenting Crypto Payments for WooCommerce

Accept USDT, TRX, BTC and other cryptocurrencies in WooCommerce through [Paymenting](https://paymenting.io).
The customer pays on the Paymenting page and the order updates itself, by signed webhooks and a background check every five minutes.

- Block checkout and classic checkout, compatible with High-Performance Order Storage (HPOS)
- Handles partial, late and repeated payments, with a note on the order for each step
- Requires WordPress 5.8+, WooCommerce and PHP 7.4+

## Install

In WordPress: **Plugins → Add New**, search for **Paymenting Crypto Payments**, then install and activate it.
It is also on [WordPress.org](https://wordpress.org/plugins/paymenting-crypto-payments/), or as a
[direct download](https://account.paymenting.io/downloads/paymenting-woocommerce.zip) with the translations included.

Then open **WooCommerce → Settings → Payments → Paymenting — Crypto** and enter the **API key** (`pk_…`) and **Secret key** (`sk_…`)
from the Paymenting panel → My websites → your site. The site must be approved there first.

The full description, FAQ and changelog are in [readme.txt](readme.txt).

## نصب (فارسی)

در پیشخوان وردپرس به **افزونه‌ها ← افزودن** بروید، **Paymenting Crypto Payments** را جستجو، نصب و فعال کنید.
سپس در **ووکامرس ← پیکربندی ← پرداخت‌ها ← Paymenting — Crypto** کلید API ‏(`pk_…`) و کلید محرمانه (`sk_…`) را از پنل پیمنتینگ ← سایت‌های من وارد کنید.
سایت باید پیش‌تر در پنل تأیید شده باشد.

## License

GPLv2 or later
