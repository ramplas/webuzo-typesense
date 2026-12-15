(function(){
	'use strict';
	var app = document.getElementById('tsp-app');
	var texts = JSON.parse(app.dataset.texts);
	var dialog = document.getElementById('tsp-dialog');
	var live = document.getElementById('tsp-live');
	var onlyAlerts = false;
	var polling = false;
	var sending = false;
	var waiting = null;
	var waitUntil = 0;
	var acting = null;

	function root(){ return document.getElementById('tsp-root'); }

	var locale = (navigator.languages || []).find(function(l){ return l.split('-')[0] === app.lang; }) || app.lang;
	var formats = {
		full: new Intl.DateTimeFormat(locale, {dateStyle: 'medium', timeStyle: 'short'}),
		clock: new Intl.DateTimeFormat(locale, {hour: '2-digit', minute: '2-digit', second: '2-digit', hourCycle: 'h23'})
	};
	var relative = new Intl.RelativeTimeFormat(locale, {numeric: 'auto'});

	function ago(date){
		var seconds = Math.round((date - Date.now()) / 1000);
		var size = Math.abs(seconds);
		if(size < 45){ return texts.now; }
		if(size < 3600){ return relative.format(Math.round(seconds / 60), 'minute'); }
		if(size < 86400){ return relative.format(Math.round(seconds / 3600), 'hour'); }
		return relative.format(Math.round(seconds / 86400), 'day');
	}

	function paintTimes(){
		expireKey();
		root().querySelectorAll('time[data-as]').forEach(function(el){
			var date = new Date(el.dateTime);
			var format = formats[el.dataset.as];
			el.textContent = format ? format.format(date) : ago(date);
			el.title = formats.full.format(date);
		});
	}

	function expireKey(){
		var box = root().querySelector('.tsp-newkey');
		if(!box){ return; }
		if(!box.dataset.until){ box.dataset.until = Date.now() + box.dataset.seconds * 1000; }
		if(Date.now() >= Number(box.dataset.until)){ box.remove(); }
	}

	function paintLog(){
		var log = root().querySelector('.tsp-log');
		if(!log){ return; }
		document.getElementById('tsp-only-alerts').checked = onlyAlerts;
		log.classList.toggle('tsp-only-alerts', onlyAlerts);
		log.scrollTop = log.scrollHeight;
	}

	var TAB_KEY = 'webuzo-typesense-tab';
	var tab = 'tsp-tab-general';
	try{ tab = sessionStorage.getItem(TAB_KEY) || tab; }catch(e){}

	function vertical(list){ return getComputedStyle(list).flexDirection === 'column'; }
	function orient(){
		var list = root().querySelector('[role="tablist"]');
		if(list){ list.setAttribute('aria-orientation', vertical(list) ? 'vertical' : 'horizontal'); }
	}

	function selectTab(id, focus){
		var tabs = Array.from(root().querySelectorAll('[role="tab"]'));
		if(!tabs.length){ return; }
		var selected = tabs.find(function(t){ return t.id === id; }) || tabs[0];
		tab = selected.id;
		try{ sessionStorage.setItem(TAB_KEY, tab); }catch(e){}
		tabs.forEach(function(t){
			t.setAttribute('aria-selected', t === selected);
			t.tabIndex = t === selected ? 0 : -1;
		});
		root().querySelectorAll('[role="tabpanel"]').forEach(function(panel){
			if(panel.getAttribute('aria-labelledby') === tab){ panel.removeAttribute('hidden'); }
			else{ panel.setAttribute('hidden', 'until-found'); }
		});
		var list = selected.parentNode;
		list.scrollLeft = selected.offsetLeft - (list.clientWidth - selected.offsetWidth) / 2;
		orient();
		if(focus){ selected.focus(); }
		openView();
		paintLog();
	}

	document.addEventListener('click', function(e){
		var target = e.target.closest('#tsp-root [role="tab"]');
		if(target){ selectTab(target.id, false); }
	});
	document.addEventListener('keydown', function(e){
		if(!e.target.matches || !e.target.matches('#tsp-root [role="tab"]')){ return; }
		var tabs = Array.from(root().querySelectorAll('[role="tab"]'));
		var i = tabs.indexOf(e.target);
		var keys = {Home: 0, End: tabs.length - 1};
		var column = vertical(e.target.parentNode);
		keys[column ? 'ArrowDown' : 'ArrowRight'] = (i + 1) % tabs.length;
		keys[column ? 'ArrowUp' : 'ArrowLeft'] = (i + tabs.length - 1) % tabs.length;
		var next = keys[e.key];
		if(next === undefined || e.ctrlKey || e.altKey || e.metaKey){ return; }
		e.preventDefault();
		selectTab(tabs[next].id, true);
	});
	document.addEventListener('beforematch', function(e){
		var panel = e.target.closest('#tsp-root [role="tabpanel"]');
		if(panel){ selectTab(panel.getAttribute('aria-labelledby'), false); }
	}, true);

	function toggle(button, open){
		var box = document.getElementById(button.dataset.toggle);
		button.setAttribute('aria-expanded', open);
		button.textContent = open ? texts.cancel : button.dataset.label;
		box.hidden = !open;
		if(open){ box.querySelector('input:not([type="hidden"]), textarea').focus(); }
	}
	document.addEventListener('click', function(e){
		var button = e.target.closest('#tsp-root [data-toggle]');
		if(button){ toggle(button, button.getAttribute('aria-expanded') !== 'true'); }
		var go = e.target.closest('#tsp-root [data-goto]');
		if(go){
			selectTab(go.dataset.goto, true);
			var create = root().querySelector('[role="tabpanel"]:not([hidden]) [data-toggle]');
			var first = root().querySelector('[role="tabpanel"]:not([hidden]) #tsp-key-name');
			if(create){ toggle(create, true); }
			else if(first){ first.focus(); }
		}
	});

	var REMOVED_KEY = 'webuzo-typesense-removed';
	function remember(on){
		try{ on ? sessionStorage.setItem(REMOVED_KEY, '1') : sessionStorage.removeItem(REMOVED_KEY); }catch(e){}
	}
	function paintRemoved(){
		var view = document.getElementById('tsp-removed');
		var removed = false;
		try{ removed = sessionStorage.getItem(REMOVED_KEY) === '1'; }catch(e){}
		if(removed && view){ root().querySelector('.tsp-sheet').replaceChildren(view.content); }
		else if(removed && !busy()){ remember(false); }
	}

	function activeView(){ return root().querySelector('[role="tabpanel"]:not([hidden]) .tsp-view'); }

	function dirty(view){
		return Array.from(view.querySelectorAll('form')).some(function(form){
			return Array.from(form.elements).some(function(el){
				if(el.type === 'checkbox' || el.type === 'radio'){ return el.checked !== el.defaultChecked; }
				if(el.tagName === 'SELECT'){
					return Array.from(el.options).some(function(o){ return o.selected !== o.defaultSelected; }) && Array.from(el.options).some(function(o){ return o.defaultSelected; });
				}
				return el.type !== 'hidden' && 'defaultValue' in el && el.value !== el.defaultValue;
			});
		});
	}

	function ask(params){
		var body = new URLSearchParams(params);
		body.set('ts_token', root().dataset.token);
		return fetch(root().dataset.url, {method: 'POST', body: body, credentials: 'same-origin', cache: 'no-store'})
			.then(function(r){ return r.text(); })
			.then(function(html){
				var box = new DOMParser().parseFromString(html, 'text/html').getElementById('tsp-fragment');
				if(!box){ throw new Error(texts.expired); }
				return Array.from(box.childNodes);
			}, function(){ throw new Error(texts.offline); });
	}

	function fault(error){
		var p = document.createElement('p');
		p.className = 'tsp-fault';
		p.setAttribute('role', 'alert');
		p.textContent = error.message;
		return [p];
	}

	function fill(box, params, quiet){
		var turn = box.turn = (box.turn || 0) + 1; // If they arrive out of order, the last one requested wins
		box.setAttribute('aria-busy', 'true');
		return ask(params).catch(function(error){
			if(quiet){ throw error; }
			return fault(error);
		}).then(function(nodes){
			if(box.turn !== turn){ return false; }
			box.replaceChildren.apply(box, nodes);
			paintTimes();
			return true;
		}).catch(function(){ return false; }).finally(function(){
			if(box.turn === turn){ box.removeAttribute('aria-busy'); }
		});
	}

	function loadView(view, params, moveFocus){
		if(params){ view.dataset.view = JSON.stringify(params); }
		view.dataset.loaded = '1';
		var current = JSON.parse(view.dataset.view);
		var data = {};
		Object.keys(current).forEach(function(key){ data['ts_q[' + key + ']'] = current[key]; });
		return fill(view, data).then(function(done){
			if(!done || !moveFocus){ return; }
			var form = view.querySelector('[data-focus]');
			var target = form ? form.querySelector('input:not([type="hidden"]), select, textarea') : view.querySelector('h3[tabindex], #tsp-q, [data-toggle], summary');
			if(target){ target.focus(); }
		});
	}

	function openView(){
		var view = activeView();
		if(view && !view.dataset.loaded){ loadView(view); }
	}

	function refreshViews(from, after, failed){
		root().querySelectorAll('.tsp-view').forEach(function(view){
			view.querySelectorAll('.tsp-form .tsp-btn').forEach(function(b){ b.disabled = false; });
			if(failed && view.id === from){ return; }
			if(view.id !== from && dirty(view)){ return; }
			delete view.dataset.loaded;
			if(view.id === from && after){ view.dataset.view = after; }
		});
		openView();
	}

	document.addEventListener('click', function(e){
		var link = e.target.closest('#tsp-root [data-open]');
		if(!link){ return; }
		var view = link.closest('.tsp-view');
		if(link.dataset.tab){
			tab = link.dataset.tab;
			view = document.getElementById(tab.replace('tab', 'view'));
			view.dataset.loaded = '1';
			selectTab(tab, false);
		}
		loadView(view, JSON.parse(link.dataset.open), true);
	});

	function search(form, page){
		form.elements['ts_q[page]'].value = page;
		var results = document.getElementById('tsp-results');
		fill(results, new FormData(form)).then(function(done){
			var summary = done && results.querySelector('[data-announce]');
			if(summary){ live.textContent = summary.textContent; }
			if(done && page > 1){ results.scrollIntoView({block: 'nearest'}); }
		});
	}
	document.addEventListener('submit', function(e){
		if(!e.target.matches('.tsp-query')){ return; }
		e.preventDefault();
		search(e.target, 1);
	});
	document.addEventListener('click', function(e){
		var button = e.target.closest('#tsp-results [data-page]');
		if(button){ search(root().querySelector('.tsp-query'), Number(button.dataset.page)); }
	});

	setInterval(function(){
		var view = document.getElementById('tsp-view-stats');
		if(view && view.dataset.loaded && view === activeView() && !document.hidden && !view.hasAttribute('aria-busy')){
			fill(view, {'ts_q[view]': 'stats'}, true);
		}
	}, 10000);

	function show(html, moveFocus){
		var next = new DOMParser().parseFromString(html, 'text/html').getElementById('tsp-root');
		if(!next){
			location.replace(root().dataset.url);
			return;
		}
		var focused = document.activeElement && document.activeElement.id;
		next = document.adoptNode(next);
		root().querySelectorAll('.tsp-view').forEach(function(view){
			var slot = next.querySelector('#' + view.id);
			if(slot){ slot.replaceWith(view); }
		});
		root().replaceWith(next);
		paintRemoved();
		paintTimes();
		selectTab(tab, false);
		var installed = root().querySelector('[role="tab"]');
		var op = root().querySelector('.tsp-op strong, .tsp-now') || (installed ? null : document.getElementById('tsp-title'));
		var text = op ? op.textContent : '';
		if(live.textContent !== text){ live.textContent = text; }
		var target = moveFocus ? document.getElementById('tsp-title') : (focused && document.getElementById(focused));
		if(target){ target.focus({preventScroll: true}); }
		if(acting && !busy()){
			var done = acting;
			acting = null;
			if(!installed){ document.getElementById('tsp-title').focus(); }
			refreshViews(done.view, done.after, root().dataset.failed === '1');
		}
	}

	function busy(){
		if(waiting !== null && (root().dataset.op !== waiting || Date.now() > waitUntil)){ waiting = null; }
		return waiting !== null || root().dataset.busy === '1' || root().dataset.sent === '1';
	}

	function poll(){
		if(polling || sending || document.hidden || dialog.open || !busy()){ return; }
		polling = true;
		fetch(root().dataset.url, {credentials: 'same-origin', cache: 'no-store'})
			.then(function(r){ return r.text(); })
			.then(function(html){
				if(dialog.open || sending){ return; }
				var next = new DOMParser().parseFromString(html, 'text/html').getElementById('tsp-root');
				if(next && waiting !== null && next.dataset.op === waiting && Date.now() < waitUntil){ return; }
				show(html, false);
			})
			.catch(function(){})
			.finally(function(){ polling = false; });
	}

	function enable(on){
		root().querySelectorAll('.tsp-form .tsp-btn').forEach(function(b){ b.disabled = !on; });
	}

	function send(form){
		var body = new URLSearchParams(new FormData(form));
		var view = form.closest('.tsp-view');
		remember(body.get('ts_action') === 'uninstall');
		acting = {view: view ? view.id : '', after: form.dataset.after || ''};
		sending = true;
		waiting = root().dataset.op;
		waitUntil = Date.now() + 30000;
		enable(false);
		fetch(form.action, {method: 'POST', body: body, credentials: 'same-origin'})
			.then(function(r){ return r.text(); })
			.then(function(html){ show(html, true); })
			.catch(function(){
				waiting = null;
				acting = null;
				enable(true);
				alert(texts.sendFailed);
			})
			.finally(function(){ sending = false; });
	}

	var pending = null;
	document.addEventListener('submit', function(e){
		var form = e.target;
		if(!form.matches('.tsp-form')){ return; }
		e.preventDefault();
		if(!form.dataset.title){ send(form); return; }
		pending = form;
		var when = form.dataset.time ? formats.full.format(new Date(form.dataset.time)) : '';
		var ok = document.getElementById('tsp-dialog-ok');
		document.getElementById('tsp-dialog-title').textContent = form.dataset.title;
		document.getElementById('tsp-dialog-text').textContent = form.dataset.text.replace('{date}', when);
		ok.textContent = form.dataset.ok;
		ok.className = 'tsp-btn ' + (form.dataset.danger ? 'tsp-btn-danger' : 'tsp-btn-primary');
		dialog.showModal();
	});
	dialog.addEventListener('close', function(){
		var form = pending;
		var confirmed = dialog.returnValue === 'ok';
		dialog.returnValue = '';
		pending = null;
		if(confirmed && form){ send(form); }
	});

	function copyText(text){
		if(navigator.clipboard && window.isSecureContext){ return navigator.clipboard.writeText(text); }
		return new Promise(function(resolve, reject){ // The panel may be opened over HTTP
			var area = document.createElement('textarea');
			area.value = text;
			area.style.position = 'fixed';
			area.style.opacity = '0';
			document.body.appendChild(area);
			area.select();
			var ok = document.execCommand('copy');
			area.remove();
			if(ok){ resolve(); }else{ reject(); }
		});
	}
	document.addEventListener('click', function(e){
		var button = e.target.closest('.tsp [data-copy]');
		if(!button){ return; }
		copyText(button.dataset.copy).then(function(){ return texts.copied; }, function(){ return texts.error; }).then(function(text){
			button.textContent = text;
			live.textContent = text === texts.copied ? text : texts.copyFailed;
			button.focus();
			setTimeout(function(){ button.textContent = texts.copy; }, 1800);
		});
	});
	document.addEventListener('change', function(e){
		if(e.target.id === 'tsp-only-alerts'){ onlyAlerts = e.target.checked; paintLog(); }
	});

	document.addEventListener('click', function(e){
		var button = e.target.closest('.tsp-langs [data-lang]');
		if(!button || button.dataset.lang === app.lang){ return; }
		document.cookie = 'webuzo_typesense_lang=' + button.dataset.lang + '; Path=/; Max-Age=31536000; SameSite=Lax' + (location.protocol === 'https:' ? '; Secure' : '');
		location.replace(root().dataset.url);
	});

	paintRemoved();
	paintTimes();
	selectTab(tab, false);
	new ResizeObserver(orient).observe(app);
	setInterval(poll, 2500);
	setInterval(paintTimes, 30000);
})();
