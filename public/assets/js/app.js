/* FysioFlow — kleine, generieke interacties. Vanilla JS, geen dependencies. */
(function () {
  "use strict";
  function qsa(sel, ctx) { return Array.prototype.slice.call((ctx || document).querySelectorAll(sel)); }

  /* Bevestigingsprompt bij destructieve/gevoelige acties. Het attribuut staat op de knop zelf
     (niet het <form>), omdat meerdere van onze formulieren meerdere submit-knoppen met
     verschillende betekenis hebben (bv. Afronden/No-show/Annuleren) — alleen de destructieve
     knop moet een bevestiging vragen, niet elke submit van dat formulier. */
  function initConfirms() {
    qsa("[data-hz-confirm]").forEach(function (el) {
      el.addEventListener("click", function (e) {
        if (!window.confirm(el.getAttribute("data-hz-confirm") || "Weet je het zeker?")) {
          e.preventDefault();
        }
      });
    });
  }

  document.addEventListener("DOMContentLoaded", function () {
    initConfirms();
  });
})();
