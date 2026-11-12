# تست‌های Cypress برای Advanced Role Manager

این پروژه دو نوع تست Cypress دارد که هدف و نیازمندی‌های متفاوتی دارند.

## ۱. Component Tests (تست‌های مستقل کامپوننت)

این تست‌ها هر کامپوننت React را به‌صورت مجزا، **بدون نیاز به سایت وردپرسی واقعی**، در یک مرورگر واقعی mount و تست می‌کنند. مناسب برای توسعه‌ی سریع و CI.

```bash
# اجرای headless (برای CI)
npm run test:component

# اجرای interactive (برای توسعه و دیباگ)
npm run test:component:open
```

فایل‌ها در `cypress/component/*.cy.js` قرار دارند. کامپوننت‌هایی که از `i18next`، تم MUI، یا `easy-peasy` store استفاده می‌کنند باید با هلپر `withProviders` (در `cypress/component/support/withProviders.js`) wrap شوند تا دقیقاً مثل محیط واقعی پلاگین رندر شوند.

## ۲. E2E Tests (تست‌های سرتاسری)

این تست‌ها روی یک سایت وردپرسی **واقعی و در حال اجرا** که پلاگین روی آن نصب و فعال است اجرا می‌شوند و کل مسیر (فرانت‌اند React + REST API + دیتابیس واقعی) را تست می‌کنند.

### پیش‌نیاز

1. یک سایت وردپرسی روی `http://localhost:8000` (یا آدرس دیگری که در `cypress.config.js` تنظیم می‌کنید) بالا و در حال اجرا باشد.
2. پلاگین Advanced Role Manager روی آن نصب و فعال باشد (شامل `composer install` و `npm run build`).
3. یک کاربر ادمین با نام کاربری/رمز عبور مشخص در دسترس باشد (پیش‌فرض: `admin` / `password` - در `cypress.config.js` بخش `env` قابل تغییر است).

### اجرا

```bash
# اجرای headless (برای CI)
npm run test:e2e

# اجرای interactive (برای توسعه و دیباگ)
npm run test:e2e:open
```

### نکات مهم درباره‌ی تست‌های E2E

- هر تست در صورت نیاز مستقیماً از طریق REST API (با `cy.restRequest()`) داده‌ی seed/cleanup انجام می‌دهد تا مستقل از سایر تست‌ها بماند.
- لاگین با `cy.session()` کش می‌شود؛ یعنی فقط در اولین فراخوانی واقعاً فرم لاگین submit می‌شود.
- تست‌های `roles`، `audit`، `rules` به صورت best-effort در `afterEach`/`beforeEach` داده‌های تستی خودشان را پاک می‌کنند، اما اگر یک تست به‌طور غیرمنتظره fail شود و crash کند، ممکن است نیاز به پاک‌سازی دستی دیتابیس تست داشته باشید.
- **هشدار:** این تست‌ها روی دیتابیس واقعی سایت هدف عملیات نوشتن (create/update/delete نقش، تغییر ماتریس دسترسی، و غیره) انجام می‌دهند. **هرگز این تست‌ها را روی یک سایت تولید (production) اجرا نکنید** - فقط روی یک محیط لوکال یا staging مخصوص تست.

## ساختار فولدر

```
cypress/
├── component/              # تست‌های کامپوننت (مستقل از وردپرس)
│   ├── support/
│   │   └── withProviders.js
│   └── *.cy.js
├── e2e/                    # تست‌های سرتاسری (نیاز به سایت واقعی)
│   ├── roles/
│   ├── matrix/
│   ├── attribution/
│   ├── audit/
│   ├── rules/
│   ├── settings/
│   └── dashboard/
├── support/
│   ├── commands.js         # دستورات مشترک (loginAsAdmin, visitPluginPage, restRequest)
│   ├── e2e.js
│   └── component.js
└── webpack.cypress.config.js
```
