(function () {
    'use strict';

    function formatBirthDate(value) {
        var digits = String(value || '').replace(/\D/g, '').slice(0, 8);

        if (digits.length <= 2) return digits.length === 2 ? digits + '/' : digits;
        if (digits.length <= 4) return digits.slice(0, 2) + '/' + digits.slice(2) + (digits.length === 4 ? '/' : '');
        return digits.slice(0, 2) + '/' + digits.slice(2, 4) + '/' + digits.slice(4);
    }

    function caretAfterDigits(formatted, count) {
        if (count <= 0) return 0;
        var seen = 0;
        for (var index = 0; index < formatted.length; index += 1) {
            if (/\d/.test(formatted.charAt(index))) {
                seen += 1;
                if (seen === count) return index + 1;
            }
        }
        return formatted.length;
    }

    function updateAge(input) {
        var output = input.dataset.ageOutput ? document.getElementById(input.dataset.ageOutput) : null;
        if (! output) return;
        var match = input.value.match(/^(\d{2})\/(\d{2})\/(\d{4})$/);
        if (! match) {
            output.textContent = '';
            return;
        }
        var birth = new Date(Number(match[3]), Number(match[2]) - 1, Number(match[1]));
        var today = new Date();
        if (birth.getFullYear() !== Number(match[3]) || birth.getMonth() !== Number(match[2]) - 1 || birth.getDate() !== Number(match[1]) || birth > today || Number(match[3]) < today.getFullYear() - 120) {
            output.textContent = '';
            return;
        }
        var age = today.getFullYear() - birth.getFullYear();
        if (today.getMonth() < birth.getMonth() || (today.getMonth() === birth.getMonth() && today.getDate() < birth.getDate())) age -= 1;
        output.textContent = ' · Edad: ' + age + ' años';
    }

    function applyBirthDateMask(input, cursor) {
        var raw = String(input.value || '');
        var currentCursor = typeof cursor === 'number' ? cursor : (input.selectionStart === null ? raw.length : input.selectionStart);
        var digitsBeforeCursor = raw.slice(0, currentCursor).replace(/\D/g, '').length;
        var formatted = formatBirthDate(raw);
        input.value = formatted;
        if (document.activeElement === input && input.setSelectionRange) {
            var nextCursor = caretAfterDigits(formatted, digitsBeforeCursor);
            input.setSelectionRange(nextCursor, nextCursor);
        }
        updateAge(input);
    }

    document.querySelectorAll('[data-date-input="birth"]').forEach(function (input) {
        input.addEventListener('keydown', function (event) {
            var cursor = input.selectionStart;
            if (event.key !== 'Backspace' || cursor === null || cursor !== input.selectionEnd || cursor <= 0 || input.value.charAt(cursor - 1) !== '/') return;
            event.preventDefault();
            var nextCursor = Math.max(0, cursor - 2);
            input.value = input.value.slice(0, nextCursor) + input.value.slice(cursor - 1);
            if (input.setSelectionRange) input.setSelectionRange(nextCursor, nextCursor);
            updateAge(input);
        });

        input.addEventListener('input', function () {
            applyBirthDateMask(input);
        });

        input.addEventListener('blur', function () {
            applyBirthDateMask(input, input.value.length);
        });

        applyBirthDateMask(input, input.value.length);
    });
}());
