// Comportamentos leves das páginas (sem dependências).
(function () {
  var script = document.currentScript;
  var base = (script && script.dataset.base) || '';
  document.documentElement.classList.add('js');

  // Menu do topo no celular: abre e fecha pelo botão "Menu".
  var topo = document.getElementById('topo');
  var botaoMenu = topo && topo.querySelector('.menu-botao');
  if (botaoMenu) {
    botaoMenu.addEventListener('click', function () {
      var aberto = topo.classList.toggle('aberto');
      botaoMenu.setAttribute('aria-expanded', aberto ? 'true' : 'false');
    });
  }

  // Listas de cartões recolhidos: botão para abrir ou fechar todos de uma vez.
  document.querySelectorAll('[data-cartoes]').forEach(function (lista) {
    var cartoes = lista.querySelectorAll('details.cartao');
    if (cartoes.length < 2) return;
    var barra = document.createElement('div');
    barra.className = 'acoes-cartoes';
    var botao = document.createElement('button');
    botao.type = 'button';
    botao.className = 'link';
    function atualizar() {
      var todosAbertos = Array.prototype.every.call(cartoes, function (c) { return c.open; });
      botao.textContent = todosAbertos ? 'Recolher todos' : 'Abrir todos';
      return todosAbertos;
    }
    botao.addEventListener('click', function () {
      var abrir = !atualizar();
      cartoes.forEach(function (c) { c.open = abrir; });
      atualizar();
    });
    cartoes.forEach(function (c) { c.addEventListener('toggle', atualizar); });
    atualizar();
    barra.appendChild(botao);
    lista.parentNode.insertBefore(barra, lista);
  });

  // Abre o cartão indicado no endereço (ex.: #votacao-12).
  if (location.hash) {
    var alvo = document.getElementById(location.hash.slice(1));
    if (alvo && alvo.tagName === 'DETAILS') alvo.open = true;
  }

  // Município: carrega a lista do estado escolhido.
  document.querySelectorAll('select[data-municipios]').forEach(function (selUf) {
    var selMun = document.getElementById(selUf.dataset.municipios);
    if (!selMun) return;
    function carregar() {
      var valor = selMun.dataset.valor || '';
      selMun.length = 1;
      if (!selUf.value) return;
      fetch(base + '/api/municipios?uf=' + encodeURIComponent(selUf.value))
        .then(function (r) { return r.json(); })
        .then(function (lista) {
          lista.forEach(function (m) {
            var op = new Option(m.nome, m.id, false, String(m.id) === valor);
            selMun.add(op);
          });
        });
    }
    selUf.addEventListener('change', function () { selMun.dataset.valor = ''; carregar(); });
    carregar();
  });

  // Confirmação antes de ações que apagam dados.
  document.querySelectorAll('form[data-confirmar]').forEach(function (f) {
    f.addEventListener('submit', function (ev) {
      if (!window.confirm(f.dataset.confirmar)) ev.preventDefault();
    });
  });

  // PWA: service worker só para os arquivos estáticos.
  if ('serviceWorker' in navigator) {
    navigator.serviceWorker.register(base + '/sw.js').catch(function () {});
  }
})();
