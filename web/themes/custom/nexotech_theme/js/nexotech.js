(function () {
  'use strict';

  const $ = (s, r = document) => r.querySelector(s);
  const $$ = (s, r = document) => Array.from(r.querySelectorAll(s));
  const fmt = n => 'S/ ' + Number(n).toLocaleString('es-PE', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
  const esc = s => String(s).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));

  let category = 'Todos';
  let cart = [];
  try {
    cart = JSON.parse(localStorage.getItem('nexotech_cart') || '[]')
      .filter(x => x && x.id && isFinite(x.p) && x.qty > 0);
  } catch (e) { cart = []; }

  const catalog = () => $$('.product').map(el => ({ id: el.dataset.id, n: el.dataset.name, p: parseFloat(el.dataset.price), stock: parseInt(el.dataset.stock, 10) }));
  const stockOf = id => { const p = catalog().find(x => x.id === id); return p ? p.stock : Infinity; };
  const noMore = n => alert(n > 0 ? 'Solo quedan ' + n + ' unidades.' : 'Producto agotado.');
  const total = () => cart.reduce((a, x) => a + x.qty * x.p, 0);
  const saveCart = () => { try { localStorage.setItem('nexotech_cart', JSON.stringify(cart)); } catch (e) {} };

  /* ---------- Catálogo ---------- */
  function render() {
    const grid = $('#grid');
    if (!grid) return;
    const q = (($('#search') || {}).value || '').toLowerCase().trim();
    let n = 0;
    $$('.product', grid).forEach(el => {
      const ok = (category === 'Todos' || el.dataset.cat === category) && el.dataset.search.includes(q);
      el.hidden = !ok;
      if (ok) n++;
    });
    const rc = $('#resultCount'); if (rc) rc.textContent = n + ' productos';
    const em = $('#emptyMsg'); if (em) em.hidden = n > 0;
    $$('.chip').forEach(c => c.classList.toggle('active', c.dataset.cat === category));
  }
  function choose(cat, scroll) {
    category = cat;
    render();
    if (scroll) scrollCatalog();
  }
  function scrollCatalog() {
    const c = $('#catalogo');
    if (c) c.scrollIntoView({ behavior: 'smooth' });
  }

  /* ---------- Carrito ---------- */
  function add(id) {
    const p = catalog().find(x => x.id === String(id));
    if (!p) return;
    const line = cart.find(x => x.id === p.id);
    if ((line ? line.qty : 0) >= p.stock) { noMore(p.stock); return; }
    if (line) line.qty++; else cart.push({ ...p, qty: 1 });
    updateCart();
  }
  function changeQty(id, d) {
    const line = cart.find(x => x.id === id);
    if (!line) return;
    if (d > 0 && line.qty >= stockOf(id)) { noMore(stockOf(id)); return; }
    line.qty += d;
    if (line.qty <= 0) cart = cart.filter(x => x.id !== id);
    updateCart();
  }
  function removeItem(id) { cart = cart.filter(x => x.id !== id); updateCart(); }
  function updateCart() {
    saveCart();
    $('#count').textContent = cart.reduce((a, x) => a + x.qty, 0);
    $('#cartItems').innerHTML = cart.length ? cart.map(x =>
      `<div class="cart-line"><div><b>${esc(x.n)}</b><br><small>${fmt(x.p)} c/u</small><div class="cart-controls">` +
      `<button type="button" data-action="qty-minus" data-id="${esc(x.id)}" aria-label="Quitar uno">−</button><b>${x.qty}</b>` +
      `<button type="button" data-action="qty-plus" data-id="${esc(x.id)}" aria-label="Agregar uno">+</button>` +
      `<button type="button" class="cart-remove" data-action="remove" data-id="${esc(x.id)}">Eliminar</button></div></div><b>${fmt(x.qty * x.p)}</b></div>`
    ).join('') : '<p>Tu carrito está vacío.</p>';
    $('#sum').textContent = 'Total: ' + fmt(total());
    const b = $('.checkout');
    b.disabled = !cart.length;
    b.style.opacity = cart.length ? '1' : '.5';
  }
  const cartToggle = v => $('#overlay').classList.toggle('open', v);

  /* ---------- Checkout ---------- */
  function checkoutStart() {
    if (!cart.length) { alert('Agrega productos al carrito antes de continuar.'); return; }
    const f = $('#checkoutForm');
    f.reset(); f.style.display = 'grid';
    showPayment();
    $('#orderSuccess').hidden = true;
    $('#checkoutSummary').style.display = 'block';
    $('#checkoutSummary').innerHTML = cart.map(x => `<div><span>${x.qty} × ${esc(x.n)}</span><b>${fmt(x.qty * x.p)}</b></div>`).join('') +
      `<div class="sum-total"><span>Total a pagar</span><b>${fmt(total())}</b></div>`;
    cartToggle(false);
    $('#checkoutOverlay').classList.add('open');
  }
  function showPayment() {
    const m = ($('input[name="payment"]:checked') || {}).value;
    $('#yapeBox').hidden = m !== 'Yape';
    $('#yapeAmount').textContent = fmt(total());
    $('.confirm').textContent = m === 'Tarjeta' ? 'Ir a pagar con tarjeta' : 'Confirmar pedido';
  }
  const checkoutClose = () => $('#checkoutOverlay').classList.remove('open');
  async function submitOrder(e) {
    e.preventDefault();
    if (!cart.length) return;
    const f = e.target;
    const v = k => f.elements[k].value.trim();
    if (!v('customer') || !v('phone') || !v('city') || !v('address') || !v('payment')) {
      alert('Completa todos los datos para continuar.'); return;
    }
    const button = $('.confirm', f);
    button.disabled = true;
    try {
      const r = await fetch('/api/checkout', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
          customer: v('customer'), phone: v('phone'), city: v('city'), address: v('address'), payment: v('payment'),
          items: cart.map(x => ({ id: x.id, qty: x.qty }))
        })
      });
      const d = await r.json();
      if (d.redirect) { window.location.href = d.redirect; return; }
      if (!r.ok) { alert(d.error || 'No se pudo registrar el pedido.'); return; }
      f.style.display = 'none';
      $('#checkoutSummary').style.display = 'none';
      $('#yapeBox').hidden = true;
      const ok = $('#orderSuccess');
      ok.innerHTML = '<h3>' + esc(d.title) + '</h3><p>' + esc(d.message) + '</p>' +
        (d.yape ? '<img class="yape-qr" src="' + esc($('#yapeQr').getAttribute('src')) + '" alt="QR de Yape">' : '') +
        '<a class="btn btn-wa" target="_blank" rel="noopener" href="' + esc(d.whatsapp) + '">' + (d.yape ? 'Enviar captura por WhatsApp' : 'Coordinar por WhatsApp') + '</a>' +
        '<a class="btn btn-light" href="' + esc(d.receipt) + '">Descargar nota de venta (PDF)</a>';
      ok.hidden = false;
      cart = []; updateCart();
    } catch (err) {
      alert('No se pudo conectar con la tienda. Intenta de nuevo.');
    } finally {
      button.disabled = false;
    }
  }

  /* ---------- Carrusel ---------- */
  let promoIndex = 0, promoTimer;
  function showPromo(i) {
    const slides = $$('.promo-slide'), dots = $$('.promo-dots button');
    if (!slides.length) return;
    promoIndex = (i + slides.length) % slides.length;
    slides.forEach((s, k) => s.classList.toggle('active', k === promoIndex));
    dots.forEach((d, k) => d.classList.toggle('active', k === promoIndex));
  }
  function restartPromo() {
    clearInterval(promoTimer);
    if (!window.matchMedia('(prefers-reduced-motion: reduce)').matches) promoTimer = setInterval(() => showPromo(promoIndex + 1), 5500);
  }
  const movePromo = s => { showPromo(promoIndex + s); restartPromo(); };

  /* ---------- Chat Nova (Drupal -> n8n -> Groq) ---------- */
  function bubble(t, who) {
    const d = document.createElement('div');
    d.className = 'bubble ' + who;
    d.textContent = t;
    const m = $('#messages'); m.appendChild(d); m.scrollTop = m.scrollHeight;
    return d;
  }
  const history = [];
  async function send(t) {
    if (!t.trim()) return;
    bubble(t, 'user');
    const wait = bubble('Escribiendo…', 'bot typing');
    try {
      const r = await fetch('/api/chat', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ message: t, history: history.slice(-6) }) });
      const d = await r.json();
      wait.textContent = d.reply || d.error || 'No pude responder ahora.';
      if (d.reply) {
        history.push({ who: 'user', text: t }, { who: 'bot', text: d.reply });
        if (d.reply.includes('955 512 753')) {
          const a = document.createElement('a');
          a.className = 'btn btn-wa'; a.href = 'https://wa.me/51955512753'; a.target = '_blank'; a.rel = 'noopener';
          a.textContent = 'Abrir WhatsApp';
          wait.appendChild(a);
        }
      }
    } catch (e) {
      wait.textContent = 'No pude conectar con Nova. Intenta de nuevo en un momento.';
    }
    wait.classList.remove('typing');
    const m = $('#messages'); m.scrollTop = m.scrollHeight;
  }
  function chatToggle() { $('#chat').classList.toggle('open'); $('#question').focus(); }

  /* ---------- Eventos ---------- */
  document.addEventListener('click', e => {
    if (e.target.id === 'overlay') { cartToggle(false); return; }
    const t = e.target.closest('[data-action]');
    if (!t) return;
    const a = t.dataset.action, id = t.dataset.id;
    switch (a) {
      case 'add': add(id); break;
      case 'qty-minus': changeQty(id, -1); break;
      case 'qty-plus': changeQty(id, 1); break;
      case 'remove': removeItem(id); break;
      case 'cart-open': cartToggle(true); break;
      case 'cart-close': cartToggle(false); break;
      case 'checkout-start': checkoutStart(); break;
      case 'checkout-close': checkoutClose(); break;
      case 'choose': if ($('#grid')) choose(t.dataset.cat, t.dataset.scroll === '1'); break;
      case 'scroll-catalog': scrollCatalog(); break;
      case 'search': render(); break;
      case 'promo-prev': movePromo(-1); break;
      case 'promo-next': movePromo(1); break;
      case 'promo-go': showPromo(parseInt(t.dataset.i, 10)); restartPromo(); break;
      case 'chat-toggle': chatToggle(); break;
      case 'quick': send(t.dataset.q); break;
    }
  });
  document.addEventListener('error', e => {
    const i = e.target;
    if (i && i.tagName === 'IMG' && !i.dataset.fb) {
      i.dataset.fb = '1';
      i.src = 'https://placehold.co/600x420/f1f4f8/536074?text=Imagen+no+disponible';
    }
  }, true);

  const s = $('#search'); if (s) s.addEventListener('input', render);
  $('#chatForm').addEventListener('submit', e => { e.preventDefault(); const f = $('#question'); send(f.value); f.value = ''; });
  $('#checkoutForm').addEventListener('submit', submitOrder);
  $('#checkoutForm').addEventListener('change', showPayment);
  const promo = $('#promoCarousel');
  if (promo) {
    promo.addEventListener('mouseenter', () => clearInterval(promoTimer));
    promo.addEventListener('mouseleave', restartPromo);
    promo.addEventListener('focusin', () => clearInterval(promoTimer));
    promo.addEventListener('focusout', restartPromo);
    restartPromo();
  }

  // Sincroniza el carrito guardado con los productos actuales de Drupal.
  if ($('#grid')) {
    const cur = catalog();
    cart = cart.filter(x => cur.some(p => p.id === x.id)).map(x => ({ ...x, ...cur.find(p => p.id === x.id) }));
  }
  if ($('.pay-result[data-paid="1"]')) cart = [];
  render();
  updateCart();
}());
