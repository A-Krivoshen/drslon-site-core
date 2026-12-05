(function () {
  function ready(fn) {
    if (document.readyState !== 'loading') fn();
    else document.addEventListener('DOMContentLoaded', fn);
  }

  function escapeHtml(s) {
    return String(s).replace(/[&<>"']/g, function (ch) {
      return ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[ch];
    });
  }

  function renderItems(items) {
    var html = '<ul class="krv-check__list">';
    (items || []).forEach(function (item) {
      var status = item.status === 'green' || item.status === 'red' ? item.status : 'yellow';
      var label = status === 'green' ? 'норма' : (status === 'red' ? 'плохо' : 'смотрите');
      html += '<li class="is-' + status + '"><strong>' + escapeHtml(item.title || '') + '</strong> <span>' + label + '</span><p>' + escapeHtml(item.text || '') + '</p></li>';
    });
    return html + '</ul>';
  }

  function renderFindings(findings) {
    if (!findings || !findings.length) return '';
    var html = '<div class="krv-check__findings"><h3>Что сказала база</h3>';
    findings.forEach(function (row) {
      html += '<article><h4>' + escapeHtml(row.label || '') + (row.version ? ' ' + escapeHtml(row.version) : '') + '</h4>';
      if (!row.applies && !row.version) {
        html += '<p>Версию не видно, поэтому не утверждаю, что запись про этот сайт. В базе она есть.</p>';
      }
      if (row.severity) html += '<p>Оценка: ' + escapeHtml(row.severity) + '.</p>';
      if (row.fixed) html += '<p>В базе закрыто начиная с версии ' + escapeHtml(row.fixed) + '.</p>';
      if (row.cves && row.cves.length) {
        html += '<ul>';
        row.cves.forEach(function (cve) {
          if (cve.link) html += '<li><a href="' + escapeHtml(cve.link) + '" rel="noopener noreferrer">' + escapeHtml(cve.id) + '</a></li>';
          else html += '<li>' + escapeHtml(cve.id) + '</li>';
        });
        html += '</ul>';
      }
      html += '</article>';
    });
    return html + '</div>';
  }

  ready(function () {
    var roots = document.querySelectorAll('[data-krv-check]');
    if (!roots.length || !window.krvTools) return;
    roots.forEach(function (root) {
      var form = root.querySelector('form');
      var out = root.querySelector('[data-krv-check-out]');
      if (!form || !out) return;
      form.addEventListener('submit', function (event) {
        event.preventDefault();
        var url = form.url.value.trim();
        if (!url) return;
        out.innerHTML = '<p>Смотрю…</p>';
        var button = form.querySelector('button');
        if (button) button.disabled = true;
        fetch(krvTools.root + root.getAttribute('data-krv-check'), {
          method: 'POST',
          credentials: 'same-origin',
          headers: {
            'Content-Type': 'application/json',
            'X-WP-Nonce': krvTools.nonce
          },
          body: JSON.stringify({ url: url })
        }).then(function (res) {
          return res.json().then(function (data) {
            return { status: res.status, data: data };
          });
        }).then(function (result) {
          var data = result.data || {};
          if (data.message && !data.items) {
            out.innerHTML = '<p class="krv-check__err">' + escapeHtml(data.message) + '</p>';
            return;
          }
          if (data.error && !data.items) {
            out.innerHTML = '<p class="krv-check__err">' + escapeHtml(data.error) + '</p>';
            return;
          }
          if (data.data && data.data.status) {
            out.innerHTML = '<p class="krv-check__err">' + escapeHtml(data.message || 'Не вышло.') + '</p>';
            return;
          }
          out.innerHTML = renderItems(data.items) + renderFindings(data.findings);
        }).catch(function () {
          out.innerHTML = '<p class="krv-check__err">Запрос не дошёл. Попробуйте ещё раз.</p>';
        }).finally(function () {
          if (button) button.disabled = false;
        });
      });
    });
  });
})();
