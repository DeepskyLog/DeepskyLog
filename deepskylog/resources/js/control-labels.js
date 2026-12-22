// Names for controls of WireUI, PowerGrid and Aladin that a screen reader
// would otherwise announce as "button" or "edit" only. Their markup comes from
// the packages, so they are named here, in the language of the page
// (#dsl-control-labels in the app layout), and again after every Livewire
// update, which takes the attributes away.
const textOf = (element) =>
    (element?.textContent ?? "").replace(/\s+/g, " ").trim();

const setLabel = (element, label) => {
    if (label && !element.getAttribute("aria-label")) {
        element.setAttribute("aria-label", label);
    }
};

const isNamed = (element) =>
    element.hasAttribute("aria-label") ||
    element.hasAttribute("aria-labelledby") ||
    element.title !== "";

// The label of a WireUI field: its own (not the <label> WireUI also uses as the
// box around the field), else one written next to the field
const FIELD_BOX = "form.wrapper.container";

function fieldLabel(wrapper) {
    const own = [...wrapper.querySelectorAll("label")].find(
        (label) => label.dataset.name !== FIELD_BOX,
    );
    const beside = wrapper.parentElement?.previousElementSibling;

    return textOf(own ?? (beside?.tagName === "LABEL" ? beside : null)).replace(
        /\s*:$/,
        "",
    );
}

function nameWireUi(texts) {
    document.querySelectorAll("[form-wrapper]").forEach((wrapper) => {
        const label = fieldLabel(wrapper);

        wrapper.querySelectorAll("input:not([type=hidden])").forEach((input) => {
            const labelled = [...(input.labels ?? [])].some(
                ({ dataset }) => dataset.name !== FIELD_BOX,
            );
            if (!isNamed(input) && !labelled) {
                setLabel(input, label || input.placeholder);
            }
        });

        // The button of a select shows the chosen value, which stays part of its name
        wrapper
            .querySelectorAll('button.truncate[tabindex="-1"]')
            .forEach((button) => {
                const name = [label || texts.choose, textOf(button)]
                    .filter(Boolean)
                    .join(": ");
                if (button.getAttribute("aria-label") !== name) {
                    button.setAttribute("aria-label", name);
                }
            });

        wrapper.querySelectorAll("button").forEach((button) => {
            if (isNamed(button) || textOf(button) !== "") {
                return;
            }
            const action = [...button.attributes]
                .filter(({ name }) => name.startsWith("x-on:click"))
                .map(({ value }) => value)
                .join();
            let text = texts.choose;
            if (/unSelect|removeSelected/.test(action)) {
                text = texts.remove;
            } else if (/clear/.test(action)) {
                text = texts.clear;
            } else if (
                action === "toggle" &&
                wrapper.querySelector("input[type=password], input[x-bind\\:type]")
            ) {
                text = texts.password;
            }
            setLabel(button, label ? `${text}: ${label}` : text);
        });
    });
}

function namePowerGrid(texts) {
    document
        .querySelectorAll('button[x-on\\:click^="toggleExpanded"]')
        .forEach((button) => setLabel(button, texts.details));

    document
        .querySelectorAll('input[x-data="pgSelectAll"]')
        .forEach((input) => setLabel(input, texts.selectAll));

    document
        .querySelectorAll('input[x-on\\:click*="pgBulkActions"]')
        .forEach((input) => {
            const name = textOf(input.closest("tr")?.querySelector("td a"));
            setLabel(input, name ? `${texts.select}: ${name}` : texts.select);
        });

    // "Contains", "Is", … of a column's filter, named after its text field
    document
        .querySelectorAll('select[data-cy^="input_text_options_"]')
        .forEach((select) => {
            const input = select
                .closest("[data-column], th, td")
                ?.querySelector("input[placeholder]");
            const name = input?.placeholder;
            setLabel(select, name ? `${texts.choose}: ${name}` : texts.choose);
        });

    // A switch is named after its column
    document
        .querySelectorAll('[x-data="pgToggleable"][role="switch"]')
        .forEach((toggle) => {
            const cell = toggle.closest("td");
            const header = cell?.closest("table")?.querySelector("thead tr")
                ?.children[cell.cellIndex];
            setLabel(toggle, textOf(header) || texts.select);
        });

    // The columns with the detail arrow and the buttons of a row have no title
    document
        .querySelectorAll("th[x-show='hasHiddenElements'], th[scope='col']")
        .forEach((header) => {
            if (
                textOf(header) === "" &&
                !header.querySelector("input, button")
            ) {
                const name = document.createElement("span");
                name.className = "sr-only";
                name.textContent = header.hasAttribute("x-show")
                    ? texts.details
                    : texts.actions;
                header.append(name);
            }
        });
}

// A part of the page that scrolls sideways can be scrolled with the keyboard
// when it holds nothing else that takes the focus
function focusScrollers(texts) {
    document.querySelectorAll(".overflow-x-auto").forEach((element) => {
        const scrolls = element.scrollWidth > element.clientWidth + 1;
        const focusable = element.querySelector(
            "a[href], button, input, select, textarea, [tabindex]",
        );
        if (scrolls && !focusable && !element.hasAttribute("tabindex")) {
            element.tabIndex = 0;
            element.setAttribute("role", "region");
            setLabel(element, texts.table);
        }
    });
}

function nameControls(texts) {
    nameWireUi(texts);
    namePowerGrid(texts);
    document
        .querySelectorAll("select.aladin-frameChoice")
        .forEach((select) => setLabel(select, texts.frame));
    focusScrollers(texts);
}

function start() {
    const data = document.getElementById("dsl-control-labels");
    if (!data) {
        return;
    }
    const texts = JSON.parse(data.textContent);
    let waiting = false;
    const later = () => {
        if (!waiting) {
            waiting = true;
            setTimeout(() => {
                waiting = false;
                nameControls(texts);
            }, 200);
        }
    };

    nameControls(texts);
    new MutationObserver(later).observe(document.body, {
        childList: true,
        subtree: true,
        attributeFilter: ["aria-label"],
    });
}

if (document.readyState === "loading") {
    document.addEventListener("DOMContentLoaded", start);
} else {
    start();
}
