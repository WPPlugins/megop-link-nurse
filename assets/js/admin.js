(function () {
	'use strict';
	/* -------------------------------------------------------------------
	 * Translation for this screen's JavaScript.
	 *
	 * wp-i18n is a declared dependency of this script, so wp.i18n is on the
	 * page before this line runs. The fallbacks below exist only so that a
	 * stripped or mis-ordered load costs the English source strings and
	 * nothing else: a screen in English still works, a screen that throws
	 * does not.
	 *
	 * megopFmt is wp.i18n.sprintf, named apart so nothing here depends on a
	 * global called sprintf that another plugin may also want.
	 * ------------------------------------------------------------------- */
	var megopI18n = (typeof wp !== 'undefined' && wp && wp.i18n) ? wp.i18n : null;
	var __ = megopI18n ? megopI18n.__ : function (s) { return s; };
	var _x = megopI18n ? megopI18n._x : function (s) { return s; };
	var megopFmt = megopI18n ? megopI18n.sprintf : function (f) {
	    var a = Array.prototype.slice.call(arguments, 1);
	    return String(f).replace(/%(\d+)\$[sd]/g, function (m, i) { return a[i - 1]; })
	                    .replace(/%[sd]/g, function () { return a.shift(); });
	};

	var running = false, results = [], failCount = 0, filter = 'all', search = '';

	function $(id){ return document.getElementById(id); }

	/*
	 * Serialise one value into the body under `key`.
	 *
	 * The old version handled strings and arrays and passed anything else
	 * straight to URLSearchParams.append(), which stringifies it. An object
	 * therefore went over the wire as the literal text "[object Object]" -
	 * which is exactly what happened to the settings form: PHP received a
	 * string where it expected an array, every key was missing, and
	 * MEGOLINU_Settings::save() answered with the defaults. The form looked
	 * like it saved and nothing was ever stored.
	 *
	 * Nested keys are written in PHP's own bracket notation, so settings
	 * arrive as $_POST['settings']['batch_size'] and list fields as
	 * $_POST['settings']['broken_codes'][].
	 */
	function appendParam(body, key, value){
		if (value === null || typeof value === 'undefined') { return; }
		if (Array.isArray(value)) {
			value.forEach(function(item){ appendParam(body, key + '[]', item); });
			return;
		}
		if (typeof value === 'object') {
			Object.keys(value).forEach(function(k){ appendParam(body, key + '[' + k + ']', value[k]); });
			return;
		}
		if (typeof value === 'boolean') { value = value ? 1 : 0; }
		body.append(key, value);
	}

	function post(action, extra){
		var body = new URLSearchParams();
		body.append('action', action); body.append('nonce', MEGOLINU.nonce);
		if (extra) Object.keys(extra).forEach(function(k){ appendParam(body, k, extra[k]); });
		return fetch(MEGOLINU.ajax, { method:'POST', credentials:'same-origin',
			headers:{'Content-Type':'application/x-www-form-urlencoded'}, body:body.toString() })
			.then(function(r){ if(!r.ok) throw new Error('HTTP '+r.status); return r.json(); });
	}

	function setBadge(s){
		var b = $('mln-status-badge'); b.className='mln-badge'; var t=MEGOLINU.i18n.idle;
		if(s==='running'){b.classList.add('is-running');t=MEGOLINU.i18n.running;}
		else if(s==='stopping'){b.classList.add('is-stopping');t=MEGOLINU.i18n.stopping;}
		else if(s==='stopped'){b.classList.add('is-stopped');t=MEGOLINU.i18n.stopped;}
		else if(s==='done'){b.classList.add('is-done');t=MEGOLINU.i18n.done;}
		b.textContent=t;
	}
	/*
	 * The one line of feedback this screen has.
	 *
	 * `tone` paints it: 'ok' green, 'bad' red, anything else the neutral brown
	 * it has always been. Saving used to call this with no tone and no else
	 * branch, so a failed save said exactly what a successful one said -
	 * nothing - and the only way to know was to reload the page.
	 */
	function setMsg(t, tone){
		var el = $('mln-msg');
		el.className = 'mln-msg' + (tone ? ' is-' + tone : '');
		el.textContent = t || '';
	}

	function updateProgress(st){
		var total=st.total||0, done=st.processed||0, pct= total? Math.round(done/total*100):0;
		$('mln-bar').style.width = pct+'%';
		$('mln-processed').textContent=done; $('mln-total').textContent=total;
		$('mln-found').textContent=st.links_found||0;
		$('mln-broken').textContent=st.links_broken||0;
		$('mln-redirect').textContent=st.links_redirect||0;
		$('mln-manual').textContent=st.links_manual||0;
		if($('mln-blacklist')) $('mln-blacklist').textContent=st.links_blacklist||0;
		if($('mln-ignored')) $('mln-ignored').textContent=st.links_ignored||0;
		$('mln-undo').hidden = !st.has_backups;
	}

	function esc(s){ var d=document.createElement('div'); d.textContent=s==null?'':s; return d.innerHTML.replace(/"/g,'&quot;').replace(/'/g,'&#39;'); }
	function codeClass(c){ return (c===404||c===410)?'mln-code-404':(c>=300&&c<400?'mln-code-3xx':'mln-code-4xx'); }

	function matches(r){
			if (r.fixed) return false;
			if (filter==='broken' && r.action!=='broken') return false;
		if (filter==='redirect' && r.action!=='redirect') return false;
		if (filter==='manual' && r.action!=='manual') return false;
		if (filter==='blacklist' && r.action!=='blacklist') return false;
		if (filter==='ignore' && r.action!=='ignore') return false;
		if (filter==='external' && r.scope!=='external') return false;
		if (search){
			var hay = (r.url+' '+r.final_url+' '+r.source_label+' '+r.source_type).toLowerCase();
			if (hay.indexOf(search)<0) return false;
		}
		return true;
	}

	function tag(action){
		if(action==='broken') return '<span class="mln-tag mln-tag-broken">'+esc(MEGOLINU.i18n.broken)+'</span>';
		if(action==='redirect') return '<span class="mln-tag mln-tag-redirect">'+esc(MEGOLINU.i18n.redirect)+'</span>';
		if(action==='blacklist') return '<span class="mln-tag mln-tag-blacklist" title="'+esc(MEGOLINU.i18n.blacklistHint)+'">'+esc(MEGOLINU.i18n.blacklist)+'</span>';
		if(action==='ignore') return '<span class="mln-tag mln-tag-ignore" title="'+esc(MEGOLINU.i18n.ignoreHint)+'">'+esc(MEGOLINU.i18n.ignore)+'</span>';
		return '<span class="mln-tag mln-tag-manual" title="'+esc(MEGOLINU.i18n.manualHint)+'">'+esc(MEGOLINU.i18n.manual)+'</span>';
	}

	function renderResults(){
		var tb=$('mln-tbody'); tb.innerHTML='';
		var visible = results.filter(matches);
		if(!results.length){ tb.innerHTML='<tr class="mln-empty"><td colspan="7">'+esc(MEGOLINU.i18n.noResults)+'</td></tr>'; updateSelCount(); return; }
		if(!visible.length){ tb.innerHTML='<tr class="mln-empty"><td colspan="7">'+esc(MEGOLINU.i18n.noFilter)+'</td></tr>'; updateSelCount(); return; }

		visible.forEach(function(r){
			var tr=document.createElement('tr');
			if(r.fixed) tr.className='mln-row-fixed';
			var isElem = r.field==='elementor_data';
			// A sitemap finding has no page content behind it: the URL is listed
			// in an XML file the plugin does not own, so there is nothing here to
			// rewrite. It is reported, and fixed at the source.
			var isSitemap = (r.source_kind==='sitemap');
			var fixableAction = (r.action==='broken'||r.action==='redirect'||r.action==='blacklist') && !isSitemap;
			// Only blacklist removals (which delete the link AND its anchor text) stay
			// behind a preview. Elementor redirects/broken are treated like any other row.
			var previewable = fixableAction && r.action==='blacklist';
			var checkboxFixable = fixableAction && !previewable;
			var check;
			if(r.fixed){
				check = '<span class="mln-tag mln-tag-fixed">'+esc(MEGOLINU.i18n.fixed)+'</span>';
				check += '<button type="button" class="mln-btn-undoone" data-id="'+esc(r.id)+'" title="'+esc(MEGOLINU.i18n.undoOneHint||'')+'">'+esc(MEGOLINU.i18n.undoOne)+'</button>';
			}
			else if(checkboxFixable){ check = '<input type="checkbox" class="mln-row-check" value="'+esc(r.id)+'" />'; }
			else if(previewable){ check = '<button type="button" class="mln-btn-preview" data-id="'+esc(r.id)+'">'+esc(MEGOLINU.i18n.preview)+'</button>'; }
			else {
				var lockHint = isSitemap ? MEGOLINU.i18n.sitemapHint
					: (r.action==='ignore' ? MEGOLINU.i18n.ignoreHint
					: (r.fix_hint==='rewrite_off' ? (MEGOLINU.i18n.rewriteOffHint||MEGOLINU.i18n.manualHint) : MEGOLINU.i18n.manualHint));
				check = '<span class="mln-lock" title="'+esc(lockHint)+'">—</span>';
			}
			// Direct single-link fix, available on every fixable, not-yet-fixed row
			// (including Elementor). Backend keeps a backup so it stays undoable.
			if(!r.fixed && fixableAction){ check += '<button type="button" class="mln-btn-fixthis" data-id="'+esc(r.id)+'" title="'+esc(MEGOLINU.i18n.fixThisHint||'')+'">'+esc(MEGOLINU.i18n.fixThis)+'</button>'; }
			var scope = '<span class="mln-scope mln-scope-'+esc(r.scope)+'">'+esc(r.scope==='internal'?MEGOLINU.i18n.internal:MEGOLINU.i18n.external)+'</span>';
			var field = r.field==='elementor_data' ? '<span class="mln-field-tag">Elementor</span>' : '';
			var fin = r.final_url ? '<span class="mln-final">&rarr; '+esc(r.final_url)+'</span>' : '';
			var edit = r.edit_link ? '<a class="mln-src-meta mln-edit" href="'+esc(r.edit_link)+'" target="_blank" rel="noopener">'+esc(MEGOLINU.i18n.edit)+'</a>' : '';
			var view = (isSitemap || (r.source_type && String(r.source_type).indexOf('term:')===0)) ? '' : '<a class="mln-src-meta mln-view" href="/?p='+esc(r.source_id)+'" target="_blank" rel="noopener">'+esc(MEGOLINU.i18n.view||'View')+'</a>';
			tr.innerHTML =
				'<td class="mln-col-check"><div class="mln-cell-actions">'+check+'</div></td>'+
				'<td><div class="mln-src-name">'+esc(r.source_label)+'</div><span class="mln-src-meta">'+esc(r.source_type)+(isSitemap?'':' · #'+esc(r.source_id))+'</span> '+field+' '+edit+' '+view+'</td>'+
				'<td class="mln-col-anchor">'+(r.anchor?'<span class="mln-anchor">'+esc(r.anchor)+'</span>':'<span class="mln-anchor-empty">—</span>')+'</td>'+
				'<td><a class="mln-url" href="'+esc(r.url)+'" target="_blank" rel="noopener">'+esc(r.url)+'</a> '+scope+'</td>'+
				'<td class="mln-col-target">'+(r.final_url?(String(r.final_url).indexOf('http')===0?'<a class="mln-target" href="'+esc(r.final_url)+'" target="_blank" rel="noopener">'+esc(r.final_url)+'</a>':'<span class="mln-target">'+esc(r.final_url)+'</span>'):'<span class="mln-anchor-empty">—</span>')+'</td>'+
				'<td class="mln-col-status"><span class="mln-code '+codeClass(r.status_code)+'">'+esc(r.status_code)+'</span></td>'+
				'<td class="mln-col-action">'+tag(r.action)+'</td>';
			tb.appendChild(tr);
		});
		bindRowChecks(); updateSelCount(); updateFixedNote();
	}

	function bindRowChecks(){
		Array.prototype.forEach.call(document.querySelectorAll('.mln-row-check'), function(c){ c.addEventListener('change', updateSelCount); });
		Array.prototype.forEach.call(document.querySelectorAll('.mln-btn-preview'), function(b){ b.addEventListener('click', function(){ openPreview(b.getAttribute('data-id')); }); });
		Array.prototype.forEach.call(document.querySelectorAll('.mln-btn-fixthis'), function(b){ b.addEventListener('click', function(){ onFixThis(b.getAttribute('data-id')); }); });
		Array.prototype.forEach.call(document.querySelectorAll('.mln-btn-undoone'), function(b){ b.addEventListener('click', function(){ onUndoOne(b.getAttribute('data-id')); }); });
	}
	function selectedIds(){ return Array.prototype.map.call(document.querySelectorAll('.mln-row-check:checked'), function(c){return c.value;}); }
	function updateSelCount(){
		var n=selectedIds().length;
		$('mln-selcount').textContent = n+' '+$('mln-selcount').getAttribute('data-word');
		var all=document.querySelectorAll('.mln-row-check'), sa=$('mln-select-all');
		sa.checked = all.length>0 && n===all.length; sa.indeterminate = n>0 && n<all.length;
	}

	function updateFixedNote(){
		var n=results.filter(function(r){return r.fixed;}).length;
		var el=document.getElementById('mln-fixed-note');
		if(!el){el=document.createElement('p');el.id='mln-fixed-note';el.className='mln-fixed-note';var tbl=document.getElementById('mln-table');if(tbl&&tbl.parentNode)tbl.parentNode.insertBefore(el,tbl.nextSibling);}
		el.style.display=n?'':'none';
		el.textContent=n+' '+(MEGOLINU.i18n.fixedHidden||'item(s) fixed — hidden');
	}

	function absorb(p){ if(p.state){ updateProgress(p.state); setBadge(p.state.status);} if(p.results){ results=p.results; renderResults(); } }

	function loop(){
		if(!running) return;
		post('megolinu_batch', {}).then(function(res){
			if(!res||!res.success) throw new Error('bad');
			failCount=0; absorb(res.data); setMsg('');
			var s=res.data.state.status;
			if(s==='stopped'||s==='done'){ running=false; stopUI(); return; }
			setTimeout(loop, MEGOLINU.settings.poll_delay||250);
		}).catch(function(){
			failCount++;
			if(failCount<=(MEGOLINU.settings.max_retries||4)){
				setMsg(MEGOLINU.i18n.retrying);
				setTimeout(function(){ post('megolinu_status').then(function(res){ if(res&&res.success) absorb(res.data); })
					.finally(function(){ setTimeout(loop, 800*failCount); }); }, 400);
			} else { running=false; setMsg(MEGOLINU.i18n.stalled); stopUI(); }
		});
	}

	function startUI(){ running=true; failCount=0; $('mln-scan').disabled=true; $('mln-stop').disabled=false; $('mln-export').disabled=true; }
	function stopUI(){ $('mln-scan').disabled=false; $('mln-stop').disabled=true; $('mln-export').disabled=false; }

	function onScan(){ post('megolinu_start').then(function(res){ if(!res||!res.success) return; absorb(res.data); startUI(); loop(); }); }

	function onStop(){
		if(!confirm(MEGOLINU.i18n.confirmStop)) return;
		running=false; $('mln-stop').disabled=true; setBadge('stopping');
		post('megolinu_stop').then(function(res){ if(res&&res.success) absorb(res.data); return post('megolinu_status'); })
			.then(function(res){ if(res&&res.success){ absorb(res.data); if(res.data.state.status==='stopped') setBadge('stopped'); } stopUI(); });
	}

	function onSelectAll(){
		var c=$('mln-select-all').checked;
		Array.prototype.forEach.call(document.querySelectorAll('.mln-row-check'), function(x){ x.checked=c; });
		updateSelCount();
	}

	function onRunBatch(){
		var ids=selectedIds();
		if(!ids.length){ alert(MEGOLINU.i18n.noneSel); return; }
		if(!confirm(MEGOLINU.i18n.confirmFix.replace('%d', ids.length))) return;
		$('mln-run-batch').disabled=true; setMsg(MEGOLINU.i18n.fixing);
		// Chunked fixing: 25 per request so a huge batch can never hit the PHP
		// time limit mid-loop (which applied some fixes but lost the response).
		var size=25, chunks=[], i;
		for(i=0;i<ids.length;i+=size) chunks.push(ids.slice(i,i+size));
		var tF=0,tX=0,tS=0,hasB=null;
		var step=function(idx){
			if(idx>=chunks.length){
				$('mln-run-batch').disabled=false;
				if(hasB!==null) $('mln-undo').hidden=!hasB;
				setMsg(MEGOLINU.i18n.fixedN.replace('%1$d',tF).replace('%2$d',tX).replace('%3$d',tS));
				return;
			}
			post('megolinu_fix',{ids:chunks[idx]}).then(function(res){
				if(res&&res.success){
					tF+=res.data.fixed||0; tX+=res.data.failed||0; tS+=res.data.skipped_manual||0;
					results=res.data.results; renderResults();
					hasB=res.data.has_backups;
					setMsg(MEGOLINU.i18n.fixing+' '+Math.min((idx+1)*size,ids.length)+'/'+ids.length);
				} else { tX+=chunks[idx].length; }
				step(idx+1);
			}).catch(function(){ tX+=chunks[idx].length; step(idx+1); });
		};
		step(0);
	}

	function onUndo(){
		if(!confirm(MEGOLINU.i18n.confirmUndo)) return;
		$('mln-undo').disabled=true;
		post('megolinu_undo').then(function(res){
			$('mln-undo').disabled=false;
			if(res&&res.success){ results=res.data.results; renderResults(); $('mln-undo').hidden=true; setMsg(MEGOLINU.i18n.undone.replace('%d',res.data.restored)); }
		});
	}

	function onExport(){
		$('mln-export').disabled=true; setMsg(MEGOLINU.i18n.exporting);
		post('megolinu_export').then(function(res){
			$('mln-export').disabled=false;
			if(res&&res.success&&res.data.url){ setMsg(''); window.location.href=res.data.url; }
			else setMsg(res&&res.data?res.data.message:'');
		});
	}

	function onUndoOne(id){
		if(!confirm(MEGOLINU.i18n.confirmUndoOne)) return;
		setMsg(MEGOLINU.i18n.fixing);
		post('megolinu_undo_item', {id:id}).then(function(res){
			if(res&&res.success){
				results=res.data.results; renderResults();
				$('mln-undo').hidden = !res.data.has_backups;
				setMsg(MEGOLINU.i18n.undone.replace('%d', res.data.undone||0));
			} else { setMsg(res&&res.data?res.data.message:''); }
		});
	}

	function onFixThis(id){
		if(!confirm(MEGOLINU.i18n.confirmFixOne)) return;
		setMsg(MEGOLINU.i18n.fixing);
		post('megolinu_fix', {ids:[id]}).then(function(res){
			if(res&&res.success){
				results=res.data.results; renderResults();
				$('mln-undo').hidden = !res.data.has_backups;
				setMsg(MEGOLINU.i18n.fixedN.replace('%1$d',res.data.fixed).replace('%2$d',res.data.failed).replace('%3$d',res.data.skipped_manual||0));
			} else { setMsg(res&&res.data?res.data.message:''); }
		});
	}

	var previewRowId = null;
	function openPreview(id){
		previewRowId = id;
		var modal=$('mln-modal'); modal.hidden=false;
		var body=$('mln-modal-body'); body.innerHTML='<p class="mln-prev-loading">'+esc(MEGOLINU.i18n.loadingPrev)+'</p>';
		$('mln-modal-apply').disabled=true;
		post('megolinu_preview', {id:id}).then(function(res){
			if(!res||!res.success){ body.innerHTML='<p>'+esc(res&&res.data?res.data.message:'')+'</p>'; return; }
			var p=res.data.preview, row=res.data.row, html='';
			var hint = row.action==='blacklist' ? MEGOLINU.i18n.blacklistHint : (row.field==='elementor_data' ? MEGOLINU.i18n.elemHint : '');
			if(hint) html += '<p class="mln-prev-hint">'+esc(hint)+'</p>';
			if(p.note) html += '<p class="mln-prev-note">'+esc(p.note)+'</p>';
			html += '<div class="mln-prev-block"><span class="mln-prev-lbl">'+esc(MEGOLINU.i18n.beforeLbl)+'</span><pre class="mln-prev-before">'+esc(p.before||'')+'</pre></div>';
			html += '<div class="mln-prev-block"><span class="mln-prev-lbl">'+esc(MEGOLINU.i18n.afterLbl)+'</span><pre class="mln-prev-after">'+esc(p.after||'')+'</pre></div>';
			if(!p.changed) html += '<p class="mln-prev-nochange">'+esc(MEGOLINU.i18n.noChange)+'</p>';
			body.innerHTML=html;
			$('mln-modal-apply').disabled = !p.changed;
		}).catch(function(){ body.innerHTML='<p>'+esc(MEGOLINU.i18n.noChange)+'</p>'; });
	}
	function closeModal(){ $('mln-modal').hidden=true; previewRowId=null; }
	function onModalApply(){
		if(!previewRowId) return;
		$('mln-modal-apply').disabled=true; setMsg(MEGOLINU.i18n.fixing);
		post('megolinu_fix', {ids:[previewRowId]}).then(function(res){
			if(res&&res.success){
				results=res.data.results; renderResults();
				$('mln-undo').hidden = !res.data.has_backups;
				setMsg(MEGOLINU.i18n.fixedN.replace('%1$d',res.data.fixed).replace('%2$d',res.data.failed).replace('%3$d',res.data.skipped_manual||0));
			}
			closeModal();
		});
	}

	function collectSettings(){
		function vals(sel){ return Array.prototype.map.call(document.querySelectorAll(sel+':checked'), function(c){return c.value;}); }
		return {
			batch_size:$('set-batch_size').value, time_budget:$('set-time_budget').value,
			http_timeout:$('set-http_timeout').value, poll_delay:$('set-poll_delay').value,
			follow_redirects:$('set-follow_redirects').checked?1:0, verify_404:$('set-verify_404').checked?1:0,
			skip_internal:$('set-skip_internal').checked?1:0,
			skip_query_urls:$('set-skip_query_urls')?($('set-skip_query_urls').checked?1:0):1,
			ignore_homepage_redirects:$('set-ignore_homepage_redirects').checked?1:0,
			remove_broken_images:$('set-remove_broken_images')?($('set-remove_broken_images').checked?1:0):0,
			verify_front:$('set-verify_front')?($('set-verify_front').checked?1:0):1,
			sitemap_follow:$('set-sitemap_follow')?($('set-sitemap_follow').checked?1:0):1,
			broken_codes:vals('.set-broken_codes'), post_types:vals('.set-post_types'), taxonomies:vals('.set-taxonomies'),
			action_keys:$('set-action_keys').value, exclude_domains:$('set-exclude_domains').value,
			blacklist_domains:$('set-blacklist_domains').value
		};
	}
	/*
	 * Refresh sitemap.
	 *
	 * One press, two phases. `start` clears the cached sitemap and reads the
	 * index back; `step` walks the addresses it lists and is polled until it
	 * says done, because a few hundred HTTP checks never fit in one request.
	 * The button stays disabled for the whole run so a second press cannot
	 * start a parallel walk over the same list.
	 */
	function onSitemap(){
		var btn = $('mln-sitemap');
		if (!btn || btn.disabled) { return; }
		btn.disabled = true;
		setMsg(MEGOLINU.i18n.sitemapBusy);

		function finish(msg){
			btn.disabled = false;
			setMsg(msg || MEGOLINU.i18n.sitemapFail);
		}

		function drain(res){
			if (!res || !res.success) { finish(); return; }
			absorb(res.data);
			var sm = res.data.sitemap || {};
			if (sm.status === 'done') { finish(sm.message); return; }
			if (sm.total) {
				setMsg(MEGOLINU.i18n.sitemapFollow + ' ' + sm.checked + ' / ' + sm.total);
			} else {
				setMsg(MEGOLINU.i18n.sitemapFollow);
			}
			post('megolinu_sitemap', {op:'step'}).then(drain).catch(function(){ finish(); });
		}

		post('megolinu_sitemap', {op:'start'}).then(drain).catch(function(){ finish(); });
	}

	function onSaveSettings(){
		$('mln-save-settings').disabled=true;
		setMsg('');
		post('megolinu_save_settings', {settings:collectSettings()}).then(function(res){
			$('mln-save-settings').disabled=false;
			if(res&&res.success&&res.data&&res.data.settings){
				// Repaint the form from what the server actually stored, not
				// from what was typed. If a value was clamped or rejected, the
				// field shows the stored one and the green tick is telling the
				// truth about what is on disk.
				MEGOLINU.settings = res.data.settings;
				applySettings(res.data.settings);
				setMsg(MEGOLINU.i18n.savedSet, 'ok');
			} else {
				setMsg((res&&res.data&&res.data.message) || MEGOLINU.i18n.saveFailed, 'bad');
			}
		}).catch(function(){
			$('mln-save-settings').disabled=false;
			setMsg(MEGOLINU.i18n.saveOffline, 'bad');
		});
	}

	/* Write stored settings back into the form controls. */
	function applySettings(s){
		function num(id){ if($(id)&&typeof s[id.replace('set-','')]!=='undefined'){ $(id).value = s[id.replace('set-','')]; } }
		function chk(id){ var k=id.replace('set-',''); if($(id)&&typeof s[k]!=='undefined'){ $(id).checked = !!Number(s[k]); } }
		['set-batch_size','set-time_budget','set-http_timeout','set-poll_delay'].forEach(num);
		['set-follow_redirects','set-verify_404','set-skip_internal','set-skip_query_urls',
		 'set-ignore_homepage_redirects','set-remove_broken_images','set-verify_front','set-sitemap_follow'].forEach(chk);
		if($('set-action_keys')&&s.action_keys){ $('set-action_keys').value = Array.isArray(s.action_keys)? s.action_keys.join('\n') : s.action_keys; }
		if($('set-exclude_domains')&&typeof s.exclude_domains!=='undefined'){ $('set-exclude_domains').value = s.exclude_domains; }
		if($('set-blacklist_domains')&&typeof s.blacklist_domains!=='undefined'){ $('set-blacklist_domains').value = s.blacklist_domains; }
		var codes = (s.broken_codes||[]).map(String);
		Array.prototype.forEach.call(document.querySelectorAll('.set-broken_codes'), function(c){ c.checked = codes.indexOf(String(c.value))!==-1; });
	}
	function toggleSettings(){ var p=$('mln-settings'); p.hidden=!p.hidden; }

	function setFilter(f){
		filter=f;
		Array.prototype.forEach.call(document.querySelectorAll('.mln-fbtn'), function(x){ x.classList.toggle('is-active', x.getAttribute('data-filter')===f); });
		renderResults();
	}
	function onFilter(e){
		var b=e.target.closest('.mln-fbtn'); if(!b) return;
		setFilter(b.getAttribute('data-filter'));
	}
	// Clicking a stat chip filters the table to that category and scrolls to it.
	var CHIP_FILTER={ 'mln-found':'all','mln-broken':'broken','mln-redirect':'redirect','mln-manual':'manual','mln-blacklist':'blacklist','mln-ignored':'ignore' };
	function bindChips(){
		Object.keys(CHIP_FILTER).forEach(function(id){
			var strong=$(id); if(!strong) return;
			var chip=strong.closest('.mln-chip'); if(!chip) return;
			chip.style.cursor='pointer';
			chip.title = __('Click to filter by this group', 'megop-link-nurse');
			chip.addEventListener('click', function(){
				setFilter(CHIP_FILTER[id]);
				var tbl=document.querySelector('.mln-table');
				if(tbl && tbl.scrollIntoView) tbl.scrollIntoView({behavior:'smooth', block:'start'});
			});
		});
	}

	function onSelftest(){
		$('mln-selftest').disabled=true; setMsg('Self-test\u2026');
		post('megolinu_selftest').then(function(res){
			$('mln-selftest').disabled=false;
			if(!res||!res.success){ setMsg('Self-test failed to run'); return; }
			var d=res.data, bad=[];
			(d.cases||[]).forEach(function(x){ if(!x.pass) bad.push(x.name); });
			if(window.console&&console.table) console.table(d.cases);
			setMsg('Self-test: '+d.passed+'/'+d.total+(bad.length?(' \u2014 FAILED: '+bad.join(', ')):' \u2713'));
		}).catch(function(){ $('mln-selftest').disabled=false; setMsg('Self-test error'); });
	}
	document.addEventListener('DOMContentLoaded', function(){
		$('mln-selcount').setAttribute('data-word', $('mln-selcount').textContent.replace(/^\d+\s*/, ''));
		$('mln-scan').addEventListener('click', onScan);
		$('mln-stop').addEventListener('click', onStop);
		$('mln-select-all').addEventListener('change', onSelectAll);
		$('mln-run-batch').addEventListener('click', onRunBatch);
		$('mln-undo').addEventListener('click', onUndo);
		$('mln-export').addEventListener('click', onExport);
		$('mln-selftest').addEventListener('click', onSelftest);
		var langBox=document.getElementById('mln-lang');
		if(langBox){ langBox.addEventListener('click', function(e){
			var b=e.target.closest('button'); if(!b||b.classList.contains('is-active')) return;
			post('megolinu_set_lang',{lang:b.getAttribute('data-lang')}).then(function(){ location.reload(); }).catch(function(){ location.reload(); });
		}); }
		if($('mln-sitemap')) $('mln-sitemap').addEventListener('click', onSitemap);
		$('mln-toggle-settings').addEventListener('click', toggleSettings);
		$('mln-save-settings').addEventListener('click', onSaveSettings);
		$('mln-filters').addEventListener('click', onFilter);
		$('mln-search').addEventListener('input', function(e){ search=e.target.value.toLowerCase().trim(); renderResults(); });
		if($('mln-modal-apply')) $('mln-modal-apply').addEventListener('click', onModalApply);
		if($('mln-modal-cancel')) $('mln-modal-cancel').addEventListener('click', closeModal);
		if($('mln-modal-x')) $('mln-modal-x').addEventListener('click', closeModal);
		if($('mln-modal-close')) $('mln-modal-close').addEventListener('click', closeModal);

		// Load current state WITHOUT auto-resuming. The scanner runs ONLY when the
		// user clicks "Scan". If a previous scan was left mid-run, show its partial
		// results but keep the UI idle so nothing happens automatically.
		post('megolinu_status').then(function(res){
			if(res&&res.success){ absorb(res.data); stopUI(); if(res.data.state && res.data.state.status==='running'){ setBadge('idle'); } }
		});
		bindChips();
	});
})();
