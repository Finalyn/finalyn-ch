/* Questionnaire des pages de service : quelques questions, une recommandation, puis le rendez-vous.
   Le résumé est gardé dans sessionStorage et joint à la réservation faite sur la page d'accueil. */
(function () {
  var EN = /^en/i.test(document.documentElement.lang || '');
  var T = EN
    ? { modifier: '← Change my answers', precedente: '← Previous question', sep: ': ', intro: 'Questionnaire (', reco: ' ; Recommendation: ' }
    : { modifier: '← Modifier mes réponses', precedente: '← Question précédente', sep: ' : ', intro: 'Questionnaire (', reco: ' ; Recommandation : ' };
  var forms = document.querySelectorAll('form[data-quiz]');
  Array.prototype.forEach.call(forms, function (form) {
    var panels = Array.prototype.slice.call(form.querySelectorAll('fieldset.quiz-panel'));
    var result = form.querySelector('[data-quiz-result]');
    var num = form.querySelector('[data-quiz-num]');
    var bar = form.querySelector('[data-quiz-bar]');
    var stepLine = form.querySelector('.quiz-step');
    var back = form.querySelector('[data-quiz-back]');
    var answers = {};
    var reco = { titre: '', texte: '' };
    var current = 0;

    function show(i, focus) {
      current = i;
      var done = i >= panels.length;
      panels.forEach(function (p, k) { p.hidden = done || k !== i; });
      result.hidden = !done;
      back.hidden = i === 0;
      back.textContent = done ? T.modifier : T.precedente;
      stepLine.style.visibility = done ? 'hidden' : 'visible';
      num.textContent = Math.min(i + 1, panels.length);
      bar.style.width = (done ? 100 : ((i + 1) / panels.length) * 100) + '%';
      if (done) {
        var parts = panels.map(function (p) { return p.getAttribute('data-label') + T.sep + answers[p.getAttribute('data-key')]; });
        form.querySelector('[data-quiz-title]').textContent = reco.titre;
        form.querySelector('[data-quiz-text]').textContent = reco.texte;
        form.querySelector('[data-quiz-recap]').textContent = parts.join(' \u00b7 ');
        try {
          sessionStorage.setItem('finalyn-besoin', (T.intro + form.getAttribute('data-page') + '). ' + parts.join(' ; ') + T.reco + reco.titre).slice(0, 480));
        } catch (e) {}
      }
      if (focus) {
        var target = done ? form.querySelector('[data-quiz-title]') : panels[i].querySelector('legend');
        if (target) target.focus({ preventScroll: true });
      }
    }

    form.addEventListener('click', function (e) {
      var btn = e.target.closest('.quiz-choices button');
      if (!btn) return;
      var panel = btn.closest('fieldset');
      Array.prototype.forEach.call(panel.querySelectorAll('button'), function (b) { b.setAttribute('aria-pressed', b === btn ? 'true' : 'false'); });
      answers[panel.getAttribute('data-key')] = btn.getAttribute('data-value');
      if (btn.hasAttribute('data-reco')) reco = { titre: btn.getAttribute('data-reco'), texte: btn.getAttribute('data-reco-text') };
      show(current + 1, true);
    });
    back.addEventListener('click', function () { show(current >= panels.length ? 0 : current - 1, true); });
    form.addEventListener('submit', function (e) { e.preventDefault(); });
    show(0, false);
  });
})();
