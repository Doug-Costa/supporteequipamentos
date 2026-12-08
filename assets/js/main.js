/* Support Equipamentos — interações (JS puro, sem dependências) */
(() => {
  'use strict';
  document.documentElement.classList.add('js');

  const $ = (s, c = document) => c.querySelector(s);
  const $$ = (s, c = document) => [...c.querySelectorAll(s)];
  const reduceMotion = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
  const WA_PHONE = '5511984905136';
  const EMAIL = 'marcella@supportequipamento.com.br';
  const SEND_URL = 'enviar.php';
  const GALLERY_URL = 'galeria.php';

  /* ---------- Ano no rodapé ---------- */
  const year = $('#year');
  if (year) year.textContent = new Date().getFullYear();

  /* ---------- Header ao rolar + botão topo ---------- */
  const header = $('#header');
  const toTop = $('#toTop');
  let ticking = false;
  const onScroll = () => {
    const y = window.scrollY;
    header.classList.toggle('is-scrolled', y > 40);
    toTop.classList.toggle('is-visible', y > 700);
    ticking = false;
  };
  window.addEventListener('scroll', () => { if (!ticking) { requestAnimationFrame(onScroll); ticking = true; } }, { passive: true });
  onScroll();
  toTop.addEventListener('click', () => window.scrollTo({ top: 0, behavior: reduceMotion ? 'auto' : 'smooth' }));

  /* ---------- Menu mobile ---------- */
  const burger = $('#burger');
  const nav = $('#nav');
  const setMenu = (open) => {
    nav.classList.toggle('is-open', open);
    burger.setAttribute('aria-expanded', open);
    burger.setAttribute('aria-label', open ? 'Fechar menu' : 'Abrir menu');
    document.body.style.overflow = open ? 'hidden' : '';
  };
  burger.addEventListener('click', () => setMenu(!nav.classList.contains('is-open')));
  $$('a', nav).forEach(a => a.addEventListener('click', () => setMenu(false)));
  document.addEventListener('keydown', e => { if (e.key === 'Escape' && nav.classList.contains('is-open')) setMenu(false); });
  window.matchMedia('(min-width: 992px)').addEventListener('change', e => { if (e.matches) setMenu(false); });

  /* ---------- Link ativo conforme a seção ---------- */
  const navLinks = $$('.nav ul a[href^="#"]');
  const sections = navLinks.map(a => $(a.getAttribute('href'))).filter(Boolean);
  const spy = new IntersectionObserver(entries => {
    entries.forEach(en => {
      if (en.isIntersecting) {
        navLinks.forEach(a => a.classList.toggle('is-active', a.getAttribute('href') === '#' + en.target.id));
      }
    });
  }, { rootMargin: '-45% 0px -50% 0px' });
  sections.forEach(s => spy.observe(s));

  /* ---------- Hero slider ---------- */
  const slides = $$('.hero__slide');
  const captions = [
    ['Plataforma cremalheira – SUP 30 X 150', 'Acesso às fachadas com segurança e produtividade.'],
    ['Balancim elétrico – SUP 630', 'Agilidade para pintura e limpeza de fachadas.'],
    ['Trabalho em fachadas', 'Estabilidade com alta capacidade de carga.']
  ];
  const capBox = $('.hero__card-text');
  const bar = $('#heroBar');
  const DURATION = 7000;
  let current = 0, timer = null;

  const goTo = (i) => {
    slides[current].classList.remove('is-active');
    current = (i + slides.length) % slides.length;
    const slide = slides[current];
    const img = $('img', slide);
    img.loading = 'eager';
    slide.classList.add('is-active');
    $('#heroTag').textContent = `0${current + 1} / 0${slides.length}`;
    $('#heroCapTitle').textContent = captions[current][0];
    $('#heroCapText').textContent = captions[current][1];
    capBox.classList.remove('is-changing'); void capBox.offsetWidth; capBox.classList.add('is-changing');
    restart();
  };
  const restart = () => {
    clearTimeout(timer);
    bar.classList.remove('run'); void bar.offsetWidth;
    if (reduceMotion) return;
    bar.style.setProperty('--dur', DURATION + 'ms');
    bar.classList.add('run');
    timer = setTimeout(() => goTo(current + 1), DURATION);
  };
  $('#heroNext').addEventListener('click', () => goTo(current + 1));
  $('#heroPrev').addEventListener('click', () => goTo(current - 1));
  // pré-carrega os próximos slides depois que a página carregar
  window.addEventListener('load', () => slides.forEach(s => { $('img', s).loading = 'eager'; }));
  // pausa quando a aba não está visível
  document.addEventListener('visibilitychange', () => { document.hidden ? clearTimeout(timer) : restart(); });
  // swipe no hero
  let sx = null;
  const hero = $('.hero');
  hero.addEventListener('touchstart', e => { sx = e.touches[0].clientX; }, { passive: true });
  hero.addEventListener('touchend', e => {
    if (sx === null) return;
    const dx = e.changedTouches[0].clientX - sx;
    if (Math.abs(dx) > 50) goTo(current + (dx < 0 ? 1 : -1));
    sx = null;
  });
  restart();

  /* ---------- Reveal ao rolar ---------- */
  const revealObs = new IntersectionObserver((entries, obs) => {
    entries.forEach(en => {
      if (en.isIntersecting) { en.target.classList.add('is-in'); obs.unobserve(en.target); }
    });
  }, { threshold: 0.12, rootMargin: '0px 0px -40px 0px' });
  $$('.reveal').forEach(el => revealObs.observe(el));

  /* ---------- Contadores ---------- */
  const countObs = new IntersectionObserver((entries, obs) => {
    entries.forEach(en => {
      if (!en.isIntersecting) return;
      const el = en.target, end = +el.dataset.count, dur = 1600, t0 = performance.now();
      if (reduceMotion) { el.textContent = end; obs.unobserve(el); return; }
      const step = (t) => {
        const p = Math.min((t - t0) / dur, 1);
        el.textContent = Math.round(end * (1 - Math.pow(1 - p, 3)));
        if (p < 1) requestAnimationFrame(step);
      };
      requestAnimationFrame(step);
      obs.unobserve(el);
    });
  }, { threshold: 0.6 });
  $$('[data-count]').forEach(el => countObs.observe(el));

  /* ---------- Abas (equipamentos) ---------- */
  $$('[data-tabs]').forEach(box => {
    const tabs = $$('[role="tab"]', box);
    const select = (tab) => {
      tabs.forEach(t => {
        const on = t === tab;
        t.setAttribute('aria-selected', on);
        t.tabIndex = on ? 0 : -1;
        $('#' + t.getAttribute('aria-controls')).hidden = !on;
      });
    };
    tabs.forEach((t, i) => {
      t.addEventListener('click', () => select(t));
      t.addEventListener('keydown', e => {
        if (e.key !== 'ArrowRight' && e.key !== 'ArrowLeft') return;
        const n = tabs[(i + (e.key === 'ArrowRight' ? 1 : -1) + tabs.length) % tabs.length];
        select(n); n.focus();
      });
    });
  });

  /* ---------- Galeria: categorias + carregamento dinâmico + "ver todas" ---------- */
  const VISIBLE = 12;
  const CAT_LABELS = {
    'industrial': 'Industrial',
    'hospitalar': 'Hospitalar',
    'construcao-retrofit': 'Construção e Retrofit de Fachadas Comerciais e Residenciais'
  };
  const galleryEl = $('#gallery');
  const filtersEl = $('#galleryFilters');
  const moreBtn = $('#galleryMore');
  const moreWrap = moreBtn ? moreBtn.parentElement : null;
  let activeCat = 'todas';
  let expanded = false;
  let allItems = $$('.gallery__item', galleryEl);
  let activeItems = allItems;

  /* ---------- Lightbox ---------- */
  const lb = $('#lightbox');
  const lbImg = $('#lbImg');
  const lbCount = $('#lbCount');
  let lbIndex = 0, lastFocus = null;

  const show = (i) => {
    if (!activeItems.length) return;
    lbIndex = (i + activeItems.length) % activeItems.length;
    const a = activeItems[lbIndex];
    lbImg.classList.add('is-loading');
    lbImg.onload = () => lbImg.classList.remove('is-loading');
    lbImg.src = a.getAttribute('href');
    lbImg.alt = $('img', a)?.alt || '';
    const catName = CAT_LABELS[a.dataset.cat] || '';
    lbCount.textContent = catName ? `${catName} • ${lbIndex + 1} / ${activeItems.length}` : `${lbIndex + 1} / ${activeItems.length}`;
    if (activeItems.length > 1) {
      const nxt = new Image();
      nxt.src = activeItems[(lbIndex + 1) % activeItems.length].getAttribute('href');
    }
  };
  const openLb = (i) => {
    lastFocus = document.activeElement;
    lb.hidden = false;
    document.body.style.overflow = 'hidden';
    show(i);
    $('.lightbox__close', lb).focus();
  };
  const closeLb = () => {
    lb.hidden = true;
    document.body.style.overflow = '';
    lbImg.src = 'data:,';
    if (lastFocus) lastFocus.focus();
  };

  const updateCounts = () => {
    if (!filtersEl) return;
    const counts = { todas: allItems.length, industrial: 0, hospitalar: 0, 'construcao-retrofit': 0 };
    allItems.forEach(it => {
      if (Object.prototype.hasOwnProperty.call(counts, it.dataset.cat)) counts[it.dataset.cat]++;
    });
    $$('.gallery__tab', filtersEl).forEach(btn => {
      const span = $('.gallery__count', btn);
      if (span) span.textContent = counts[btn.dataset.cat] ?? 0;
    });
  };

  const applyFilter = (cat, keepExpanded = false) => {
    activeCat = cat;
    if (!keepExpanded) expanded = false;
    if (filtersEl) {
      $$('.gallery__tab', filtersEl).forEach(btn => {
        const on = btn.dataset.cat === cat;
        btn.classList.toggle('is-active', on);
        btn.setAttribute('aria-selected', on);
      });
    }
    const emptyMsg = $('.gallery__empty', galleryEl);
    if (emptyMsg) emptyMsg.remove();

    activeItems = allItems.filter(it => cat === 'todas' || it.dataset.cat === cat);
    allItems.forEach(it => it.classList.add('is-hidden'));

    if (!activeItems.length) {
      const p = document.createElement('p');
      p.className = 'gallery__empty';
      p.textContent = 'Nenhuma foto nesta categoria no momento.';
      galleryEl.appendChild(p);
      if (moreWrap) moreWrap.hidden = true;
      return;
    }

    activeItems.forEach((it, idx) => {
      const shouldShow = expanded || idx < VISIBLE;
      it.classList.toggle('is-hidden', !shouldShow);
      if (shouldShow) {
        it.style.animationDelay = (idx % 12) * 35 + 'ms';
        it.classList.add('reveal-in');
      }
    });

    if (moreWrap) {
      moreWrap.hidden = expanded || activeItems.length <= VISIBLE;
    }
  };

  if (filtersEl) {
    filtersEl.addEventListener('click', e => {
      const btn = e.target.closest('.gallery__tab');
      if (!btn || btn.dataset.cat === activeCat) return;
      applyFilter(btn.dataset.cat, false);
    });
  }

  if (moreBtn) {
    moreBtn.addEventListener('click', () => {
      expanded = true;
      applyFilter(activeCat, true);
    });
  }

  galleryEl.addEventListener('click', e => {
    const a = e.target.closest('.gallery__item');
    if (!a) return;
    e.preventDefault();
    const idx = activeItems.indexOf(a);
    if (idx >= 0) openLb(idx);
  });

  // Inicializa com o HTML estático e depois sincroniza com galeria.php (pastas ao vivo no servidor)
  updateCounts();
  applyFilter('todas', false);

  fetch(GALLERY_URL, { cache: 'no-store', headers: { 'Accept': 'application/json' } })
    .then(r => (r.ok ? r.json() : null))
    .then(data => {
      if (!data || !data.ok || !Array.isArray(data.items) || !data.items.length) return;
      const frag = document.createDocumentFragment();
      data.items.forEach((item, i) => {
        const a = document.createElement('a');
        a.className = 'gallery__item';
        a.dataset.cat = item.cat;
        a.href = item.src;
        const img = document.createElement('img');
        img.src = item.src;
        img.alt = item.alt || `${CAT_LABELS[item.cat] || 'Obra'} – Support Equipamentos, foto ${i + 1}`;
        if (item.w) img.width = item.w;
        if (item.h) img.height = item.h;
        img.loading = 'lazy';
        img.decoding = 'async';
        const svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
        svg.setAttribute('class', 'ico');
        const use = document.createElementNS('http://www.w3.org/2000/svg', 'use');
        use.setAttribute('href', '#i-zoom');
        svg.appendChild(use);
        a.append(img, svg);
        frag.appendChild(a);
      });
      galleryEl.replaceChildren(frag);
      allItems = $$('.gallery__item', galleryEl);
      updateCounts();
      applyFilter(activeCat, expanded);
    })
    .catch(() => { /* mantém fallback estático se offline ou sem PHP */ });
  lb.addEventListener('click', e => {
    const act = e.target.closest('[data-lb]')?.dataset.lb;
    if (act === 'close') closeLb();
    else if (act === 'prev') show(lbIndex - 1);
    else if (act === 'next') show(lbIndex + 1);
    else if (e.target === lb) closeLb();
  });
  document.addEventListener('keydown', e => {
    if (lb.hidden) return;
    if (e.key === 'Escape') closeLb();
    if (e.key === 'ArrowRight') show(lbIndex + 1);
    if (e.key === 'ArrowLeft') show(lbIndex - 1);
    if (e.key === 'Tab') { // mantém o foco dentro do lightbox
      const f = $$('button', lb), first = f[0], last = f[f.length - 1];
      if (e.shiftKey && document.activeElement === first) { e.preventDefault(); last.focus(); }
      else if (!e.shiftKey && document.activeElement === last) { e.preventDefault(); first.focus(); }
    }
  });
  let lx = null;
  lb.addEventListener('touchstart', e => { lx = e.touches[0].clientX; }, { passive: true });
  lb.addEventListener('touchend', e => {
    if (lx === null) return;
    const dx = e.changedTouches[0].clientX - lx;
    if (Math.abs(dx) > 50) show(lbIndex + (dx < 0 ? 1 : -1));
    lx = null;
  });

  /* ---------- Formulário: envia por WhatsApp ou e-mail ---------- */
  const form = $('#contactForm');
  const err = $('#formError');
  let lastVia = null;
  $$('button[type="submit"]', form).forEach(b => b.addEventListener('click', () => { lastVia = b.dataset.via; }));
  $$('input, textarea', form).forEach(f => f.addEventListener('input', () => f.parentElement.classList.remove('is-invalid')));

  const status = $('#formStatus');
  const showStatus = (msg, type) => {
    status.textContent = msg;
    status.className = 'form__status form__status--' + type;
    status.hidden = false;
  };

  form.addEventListener('submit', async e => {
    e.preventDefault();
    status.hidden = true;
    const via = e.submitter?.dataset.via || lastVia || 'whatsapp';
    lastVia = null;
    let ok = true;
    $$('[required]', form).forEach(f => {
      const valid = f.value.trim() !== '' && f.checkValidity();
      f.parentElement.classList.toggle('is-invalid', !valid);
      if (!valid && ok) { f.focus(); ok = false; }
    });
    err.hidden = ok;
    if (!ok) return;

    const d = Object.fromEntries(new FormData(form));
    const lines = [
      `Olá! Meu nome é ${d.nome.trim()}.`,
      `E-mail: ${d.email.trim()}`,
      d.telefone.trim() ? `Telefone: ${d.telefone.trim()}` : '',
      `Assunto: ${d.assunto.trim()}`,
      '',
      d.mensagem.trim()
    ].filter((l, i) => l !== '' || i === 4);
    const body = lines.join('\n');

    if (via === 'email') {
      // Envia pelo servidor (enviar.php). Se o servidor não responder, abre o e-mail do visitante.
      const btn = e.submitter || $('[data-via="email"]', form);
      const originalHtml = btn.innerHTML;
      btn.disabled = true;
      btn.classList.add('is-loading');
      btn.textContent = 'Enviando…';
      try {
        const res = await fetch(SEND_URL, { method: 'POST', body: new FormData(form), headers: { 'Accept': 'application/json' } });
        const json = await res.json().catch(() => null);
        if (!json) throw new Error('sem resposta');
        if (json.ok) {
          form.reset();
          showStatus(json.msg || 'Mensagem enviada! Retornaremos em breve.', 'ok');
        } else {
          showStatus(json.msg || 'Não foi possível enviar agora.', 'error');
        }
      } catch {
        window.location.href = `mailto:${EMAIL}?subject=${encodeURIComponent('[Site] ' + d.assunto.trim())}&body=${encodeURIComponent(body)}`;
      } finally {
        btn.innerHTML = originalHtml;
        btn.disabled = false;
        btn.classList.remove('is-loading');
      }
    } else {
      window.open(`https://api.whatsapp.com/send?phone=${WA_PHONE}&text=${encodeURIComponent(body)}`, '_blank', 'noopener');
    }
  });

  /* ---------- Mapa (carrega só quando chega perto) ---------- */
  const map = $('#map');
  if (map) {
    const mapObs = new IntersectionObserver((entries, obs) => {
      if (!entries[0].isIntersecting) return;
      const ifr = document.createElement('iframe');
      ifr.src = map.dataset.src;
      ifr.title = 'Mapa: Rua Atlântico, 47 – Granja Viana II – Cotia/SP';
      ifr.loading = 'lazy';
      ifr.referrerPolicy = 'no-referrer-when-downgrade';
      map.replaceChildren(ifr);
      obs.disconnect();
    }, { rootMargin: '300px' });
    mapObs.observe(map);
  }

  /* ---------- Dica do WhatsApp aparece uma vez ---------- */
  const wa = $('.wa-float');
  setTimeout(() => { wa.classList.add('show-tip'); setTimeout(() => wa.classList.remove('show-tip'), 4000); }, 3500);
})();
