(function () {
    'use strict';

    function formatBirthDate(value) {
        var digits = String(value || '').replace(/\D/g, '').slice(0, 8);

        if (digits.length <= 2) {
            return digits.length === 2 ? digits + '/' : digits;
        }

        if (digits.length <= 4) {
            return digits.slice(0, 2) + '/' + digits.slice(2) + (digits.length === 4 ? '/' : '');
        }

        return digits.slice(0, 2) + '/' + digits.slice(2, 4) + '/' + digits.slice(4);
    }

    function applyBirthDateMask(input) {
        input.value = formatBirthDate(input.value);
    }

    document.querySelectorAll('[data-date-input="birth"]').forEach(function (input) {
        input.addEventListener('input', function () {
            applyBirthDateMask(input);
        });

        input.addEventListener('blur', function () {
            applyBirthDateMask(input);
        });

        applyBirthDateMask(input);
    });
}());
