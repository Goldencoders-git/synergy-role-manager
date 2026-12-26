import React from 'react';
import { mount } from 'cypress/react';
import i18n from '../../assets/src/i18n';
import { I18nextProvider } from 'react-i18next';
import './commands';

// Make `cy.mount()` available globally in every component spec, the same
// way `cy.visit()` is globally available in E2E specs.
Cypress.Commands.add('mount', mount);
// Custom mount که i18n رو هندل می‌کنه
Cypress.Commands.add('mountWithI18n', (component, options = {}) => {
    const { language = 'fa' } = options  // پیش‌فرض فارسی (RTL)

    // تغییر زبان قبل از mount
    return cy.then(() => {
        return i18n.changeLanguage(language);
    }).then(() => {
        return mount(
            <I18nextProvider i18n={i18n}>
                {component}
            </I18nextProvider>,
            options
        );
    });
});

Cypress.Commands.overwrite('mount', (originalFn, component, options) => {
    return cy.mountWithI18n(component, options)
})

// v1.1.15 licensing: License-Protected screens are locked unless the server
// publishes an active license (fail-closed reader in assets/src/licensing.js).
// Component specs that are not ABOUT licensing should not have to restate
// that, so publish an active license by default. A licensing spec overrides
// ARM_CONFIG in its own hook, which runs after this one.
beforeEach(() => {
    cy.window().then((win) => {
        win.ARM_CONFIG = Object.assign({}, win.ARM_CONFIG, {
            licenseActive: true,
            licenseStatus: 'active',
        });
        // The nested object survives on a reused window and takes precedence
        // in the reader, so a licensing test that set it must not leak into
        // the next test.
        delete win.ARM_CONFIG.license;
    });
});
