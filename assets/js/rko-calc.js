/* RKO calculator. Keep the math in sync with includes/tools/quote.php. */
(function (root) {
  function money(value) {
    if (typeof value === 'string') {
      value = value.replace(/[\s\u00a0]/g, '').replace(',', '.');
    }
    var n = Number(value);
    if (!isFinite(n) || n < 0) return 0;
    if (n > 1000000000000) return 1000000000000;
    return n;
  }

  function ruble(n) {
    return Math.round(n);
  }

  function percentBand(amount, bands) {
    if (amount <= 0 || !bands.length) return 0;
    var rate = Number(bands[bands.length - 1].percent);
    for (var i = 0; i < bands.length; i++) {
      var to = bands[i].to;
      if (to === null || amount <= Number(to)) {
        rate = Number(bands[i].percent);
        break;
      }
    }
    return amount * rate / 100;
  }

  function monthly(rule, receipts, idle) {
    if (!rule) return 0;
    if (rule.type === 'fixed') return ruble(Number(rule.rub));
    if (rule.type === 'fixed_idle') return idle ? 0 : ruble(Number(rule.rub));
    if (rule.type === 'threshold') {
      return receipts < Number(rule.lt) ? ruble(Number(rule.below)) : ruble(Number(rule.else));
    }
    if (rule.type === 'percent_band') {
      if (receipts <= 0 && rule.zero_if_zero) return 0;
      return ruble(percentBand(receipts, rule.bands));
    }
    return 0;
  }

  function payments(rule, count) {
    if (!rule || rule.type === 'free') return 0;
    if (rule.type === 'free_then') {
      var paid = Math.max(0, count - Number(rule.free));
      return ruble(paid * Number(rule.each));
    }
    return 0;
  }

  function stepFee(amount, free, step, fee) {
    if (amount <= free || step <= 0) return 0;
    var steps = Math.ceil((amount - free) / step - 1e-9);
    return steps * fee;
  }

  function sideAmount(rule, amount) {
    if (!rule || amount <= 0) return 0;
    if (rule.type === 'free') return 0;
    if (rule.type === 'free_then_percent') {
      if (amount <= Number(rule.free)) return 0;
      var fee = (amount - Number(rule.free)) * Number(rule.percent) / 100;
      if (rule.plus) fee += Number(rule.plus);
      return fee;
    }
    if (rule.type === 'step') {
      return stepFee(amount, Number(rule.free), Number(rule.step), Number(rule.fee));
    }
    if (rule.type === 'percent_band_min') {
      var bandFee = percentBand(amount, rule.bands);
      var min = Number(rule.min || 0);
      if (bandFee > 0 && bandFee < min) bandFee = min;
      return bandFee;
    }
    return 0;
  }

  function poolSide(rule, self, cash) {
    var leftFree = Number(rule.free);
    var plus = Number(rule.plus || 0);
    var slices = rule.slices || [];
    var cursor = 0;
    function price(amount) {
      if (amount <= 0) return 0;
      var useFree = Math.min(amount, Math.max(0, leftFree));
      leftFree -= useFree;
      var excess = amount - useFree;
      if (excess <= 0) return 0;
      var fee = 0;
      var left = excess;
      for (var i = 0; i < slices.length && left > 0; i++) {
        var to = slices[i].to;
        var room = to === null ? left : Math.max(0, Number(to) - cursor);
        var take = Math.min(left, room);
        if (take <= 0) continue;
        fee += take * Number(slices[i].percent) / 100;
        cursor += take;
        left -= take;
      }
      fee += plus;
      return fee;
    }
    return { self: ruble(price(self)), cash: ruble(price(cash)) };
  }

  function quote(tariff, input) {
    var receipts = money(input.receipts);
    var payCount = money(input.payments);
    var self = money(input.self);
    var cash = money(input.cash);
    var idle = receipts <= 0 && payCount <= 0 && self <= 0 && cash <= 0;
    var applies = true;
    var skip = '';
    if (tariff.when === 'new_ip_90' && !input.new_ip) {
      applies = false;
      skip = 'Только если ИП зарегистрировано не больше 90 дней.';
    }
    var monthlyFee = monthly(tariff.monthly, receipts, idle);
    var paymentFee = payments(tariff.payments, payCount);
    var selfFee = null;
    var cashFee = null;
    var selfNote = '';
    var cashNote = '';
    if (tariff.pool === 'self_cash' && tariff.side) {
      var split = poolSide(tariff.side, self, cash);
      selfFee = split.self;
      cashFee = split.cash;
    } else {
      if (tariff.self) selfFee = ruble(sideAmount(tariff.self, self));
      else selfNote = 'Перевод себе в открытом описании не посчитал отдельно.';
      if (tariff.cash) cashFee = ruble(sideAmount(tariff.cash, cash));
      else cashNote = 'Снятие в открытом описании этого тарифа не нашёл, в сумму не входит.';
    }
    var total = monthlyFee + paymentFee + (selfFee || 0) + (cashFee || 0);
    return {
      id: tariff.id,
      bank: tariff.bank,
      name: tariff.name,
      source: tariff.source,
      sources: tariff.sources || [],
      checked: tariff.checked || '',
      needs_review: !!tariff.needs_review,
      applies: applies,
      skip: skip,
      monthly: monthlyFee,
      payments: paymentFee,
      self: selfFee,
      cash: cashFee,
      self_note: selfNote,
      cash_note: cashNote,
      total: applies ? total : null,
      notes: tariff.notes || []
    };
  }

  function formatRub(n) {
    if (n === null || n === undefined) return 'не считаю';
    return String(Math.round(n)).replace(/\B(?=(\d{3})+(?!\d))/g, ' ') + ' ₽';
  }

  function render(rootEl) {
    var dataEl = rootEl.querySelector('[data-krv-rko-json]');
    if (!dataEl) return;
    var bundle;
    try {
      bundle = JSON.parse(dataEl.textContent || '{}');
    } catch (e) {
      return;
    }
    var tariffs = bundle.tariffs || [];
    var form = rootEl.querySelector('form');
    var out = rootEl.querySelector('[data-krv-rko-out]');
    if (!form || !out) return;

    function read() {
      return {
        receipts: form.receipts.value,
        payments: form.payments.value,
        self: form.self.value,
        cash: form.cash.value,
        new_ip: form.new_ip.checked
      };
    }

    function draw() {
      var input = read();
      var rows = tariffs.map(function (t) { return quote(t, input); });
      rows.sort(function (a, b) {
        if (a.applies !== b.applies) return a.applies ? -1 : 1;
        var at = a.total === null ? 1e15 : a.total;
        var bt = b.total === null ? 1e15 : b.total;
        return at - bt;
      });
      var best = '';
      for (var i = 0; i < rows.length; i++) {
        if (rows[i].applies) { best = rows[i].id; break; }
      }
      var links = bundle.links || [];
      function findLink(bank) {
        for (var i = 0; i < links.length; i++) {
          if (links[i].bank === bank) return links[i];
        }
        return null;
      }
      function safeUrl(url) {
        var value = String(url || '');
        return /^https:\/\//i.test(value) && !/sber-ip|tbank-ip/i.test(value);
      }
      function linkHtml(link) {
        if (!link || !safeUrl(link.url)) return '';
        var open = link.mode === 'open';
        var rel = open ? 'nofollow sponsored noopener' : 'noopener noreferrer';
        var cls = open ? 'krv-rko__open' : 'krv-rko__page';
        var label = link.label || (open ? 'Открыть счёт' : 'Тарифы банка');
        return '<a class="' + cls + '" href="' + escapeAttr(link.url) + '" rel="' + rel + '" target="_blank">' + escapeHtml(label) + '</a>';
      }
      var html = '<div class="krv-rko__banks">';
      links.forEach(function (link) {
        html += '<article class="krv-rko__bank"><h3>' + escapeHtml(link.bank) + '</h3>' + linkHtml(link) + '</article>';
      });
      html += '</div>';
      rows.forEach(function (row) {
        var cls = 'krv-rko__row';
        if (row.id === best) cls += ' is-best';
        if (!row.applies) cls += ' is-skip';
        if (row.needs_review) cls += ' is-review';
        html += '<article class="' + cls + '">';
        html += '<header><h3>' + escapeHtml(row.bank) + ': ' + escapeHtml(row.name) + '</h3>';
        html += '<p class="krv-rko__total">' + (row.applies ? formatRub(row.total) : 'не подходит') + '</p></header>';
        if (row.id === best) html += '<p class="krv-rko__best">Самый дешёвый из тех, что подходят</p>';
        if (!row.applies) html += '<p>' + escapeHtml(row.skip) + '</p>';
        html += '<ul>';
        html += '<li>Обслуживание: ' + formatRub(row.monthly) + '</li>';
        html += '<li>Платежи в другие банки: ' + formatRub(row.payments) + '</li>';
        html += '<li>Себе на карту: ' + (row.self === null ? escapeHtml(row.self_note) : formatRub(row.self)) + '</li>';
        html += '<li>Снятие: ' + (row.cash === null ? escapeHtml(row.cash_note) : formatRub(row.cash)) + '</li>';
        html += '</ul>';
        if (row.needs_review) html += '<p class="krv-rko__review">Цифра требует проверки, на сайте оставлена прошлая.</p>';
        var link = findLink(row.bank);
        if (link && link.mode === 'open') html += '<p class="krv-rko__actions">' + linkHtml(link) + '</p>';
        var pageHref = row.source;
        var pageLabel = 'Страница банка';
        if (link && link.mode !== 'open' && safeUrl(link.url)) {
          pageHref = link.url;
          pageLabel = link.label || pageLabel;
        }
        if (safeUrl(pageHref)) {
          html += '<p class="krv-rko__src">Проверено ' + escapeHtml(row.checked) + '. <a href="' + escapeAttr(pageHref) + '" rel="noopener noreferrer" target="_blank">' + escapeHtml(pageLabel) + '</a></p>';
        }
        if (row.notes && row.notes.length) {
          html += '<details><summary>Как считал</summary><ul>';
          row.notes.forEach(function (note) {
            html += '<li>' + escapeHtml(note) + '</li>';
          });
          html += '</ul></details>';
        }
        html += '</article>';
      });
      out.innerHTML = html;
    }

    form.addEventListener('input', draw);
    form.addEventListener('change', draw);
    form.addEventListener('submit', function (event) {
      event.preventDefault();
      draw();
    });
    draw();
  }

  function escapeHtml(s) {
    return String(s).replace(/[&<>"']/g, function (ch) {
      return ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[ch];
    });
  }

  function escapeAttr(s) {
    return escapeHtml(s);
  }

  var api = { quote: quote, money: money, formatRub: formatRub, render: render };
  if (typeof module !== 'undefined' && module.exports) module.exports = api;
  root.krvRkoCalc = api;

  if (typeof document !== 'undefined') {
    document.addEventListener('DOMContentLoaded', function () {
      var nodes = document.querySelectorAll('[data-krv-rko]');
      for (var i = 0; i < nodes.length; i++) render(nodes[i]);
    });
  }
})(typeof window !== 'undefined' ? window : globalThis);
