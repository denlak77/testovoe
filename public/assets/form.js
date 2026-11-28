"use strict";

const form = document.querySelector("form");
const fieldset = form.querySelector("fieldset");
const submitButton = form.querySelector('[type="submit"]');
const notice = document.querySelector("#notice");
const fields = ["name", "phone", "email", "comment"];
const storageKey = "test.currentSubmission";
let activeId = null;

try {
    activeId = sessionStorage.getItem(storageKey);
} catch {
    // The form can use an in-memory key if browser storage is unavailable.
}

function setActiveId(id) {
    activeId = id;
    try {
        if (id === null) {
            sessionStorage.removeItem(storageKey);
        } else {
            sessionStorage.setItem(storageKey, id);
        }
    } catch {
        // The current tab still retains the in-memory key.
    }
}

function showNotice(state, message) {
    notice.dataset.state = state;
    notice.textContent = message;
}

function setFieldError(name, message) {
    const input = form.elements.namedItem(name);
    document.getElementById(name + "-error").textContent = message;
    if (message) {
        input.setAttribute("aria-invalid", "true");
    } else {
        input.removeAttribute("aria-invalid");
    }
}

for (const name of fields) {
    form.elements.namedItem(name).addEventListener("input", () => setFieldError(name, ""));
}

const phoneInput = form.elements.namedItem("phone");
phoneInput.addEventListener("input", () => {
    const raw = phoneInput.value;
    const digits = raw.replace(/\D/g, "");
    if (!digits || /^\s*\+[0-689]/.test(raw)) {
        phoneInput.value = "";
        if (digits) {
            setFieldError("phone", "Введите номер с кодом +7.");
        }
        return;
    }

    const hasPrefix = raw.trimStart().startsWith("+7")
        || (/^[78]/.test(digits) && (digits.length === 1 || digits.length > 10));
    const prefixLength = Number(hasPrefix);
    const number = digits.slice(prefixLength, prefixLength + 10);
    const cursor = phoneInput.selectionStart ?? raw.length;
    const digitsBeforeCursor = raw.slice(0, cursor).replace(/\D/g, "").length;
    const digitIndex = Math.min(Math.max(digitsBeforeCursor - prefixLength, 0), number.length);

    let formatted = "+7";
    if (number.length) formatted += " (" + number.slice(0, 3);
    if (number.length > 3) formatted += ") " + number.slice(3, 6);
    if (number.length > 6) formatted += "-" + number.slice(6, 8);
    if (number.length > 8) formatted += "-" + number.slice(8, 10);

    phoneInput.value = formatted;
    const position = [...formatted.matchAll(/\d/g)][digitIndex].index + 1;
    phoneInput.setSelectionRange(position, position);
});

form.addEventListener("submit", async (event) => {
    event.preventDefault();
    if (fieldset.disabled) {
        return;
    }

    const payload = Object.fromEntries(new FormData(form));
    for (const name of fields) {
        setFieldError(name, "");
    }
    fieldset.disabled = true;
    submitButton.textContent = "Отправляем…";
    showNotice("pending", "Отправляем заявку…");

    const controller = new AbortController();
    const timeout = window.setTimeout(() => controller.abort(), 28000);
    let firstInvalidField = null;
    try {
        if (activeId === null) {
            setActiveId(crypto.randomUUID());
        }
        payload.submission_id = activeId;

        const response = await fetch(form.action, {
            method: "POST",
            headers: { "Content-Type": "application/json" },
            body: JSON.stringify(payload),
            signal: controller.signal,
        });
        const result = await response.json();

        if (response.ok && typeof result.message === "string") {
            setActiveId(null);
            form.reset();
            showNotice("success", result.message);
        } else {
            if (response.status === 409) {
                setActiveId(null);
            }
            for (const name of fields) {
                if (typeof result.errors?.[name] === "string") {
                    setFieldError(name, result.errors[name]);
                    firstInvalidField ??= form.elements.namedItem(name);
                }
            }
            showNotice("error", result.message || "Не удалось принять заявку. Попробуйте ещё раз.");
        }
    } catch {
        showNotice("error", "Нет подтверждения отправки. Попробуйте ещё раз.");
    } finally {
        window.clearTimeout(timeout);
        fieldset.disabled = false;
        submitButton.textContent = "Отправить заявку";
        firstInvalidField?.focus();
    }
});

submitButton.disabled = false;
