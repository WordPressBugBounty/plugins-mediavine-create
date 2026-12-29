/**
 * Recipe index: updates results in place.
 *
 * Everything works without this file. The form, links and page links are real;
 * this fetches the same results from the REST route instead of reloading the
 * page, and keeps the address shareable.
 */
(function () {
	'use strict'

	var TYPING_DELAY = 350
	var LISTS = ['course', 'cuisine', 'diet', 'with', 'without']
	var SUGGESTIONS = 8

	function start(root) {
		var form = root.querySelector('.cre-ri-form')
		var results = root.querySelector('.cre-ri-results')
		var status = root.querySelector('.cre-ri-status')
		var input = root.querySelector('[name=cre_q]')
		// The same search in the line of courses that follows.
		var find = root.querySelector('.cre-ri-find')
		var finder = find && find.querySelector('input')
		var sort = root.querySelector('.cre-ri-sort')
		var panel = root.querySelector('.cre-ri-panel')
		var opener = root.querySelector('.cre-ri-open')
		var browse = root.querySelectorAll('[data-cre-browse]')
		var state = JSON.parse(root.dataset.state)
		var base = Object.assign({}, state)
		Object.keys(base).forEach(function (key) { base[key] = '' })
		var timer = 0
		var request = null
		var dialog = null
		var said = null
		// What picked ingredients are called, by key.
		var names = {}
		// What is on screen, so nothing is fetched twice.
		var shown = query(state)

		/** Choices without empty ones, as "cre_q=soup&cre_time=30". */
		function query(choices) {
			var params = new URLSearchParams()
			Object.keys(choices).forEach(function (key) {
				if (choices[key]) params.set('cre_' + key, choices[key])
			})
			return params.toString().replace(/%2C/g, ',')
		}

		/** Shareable address for a set of choices. */
		function address(choices) {
			var url = new URL(form.action)
			var own = url.searchParams.toString()
			url.search = [own, query(choices)].filter(Boolean).join('&')
			return url.toString()
		}

		function fromAddress() {
			var params = new URLSearchParams(window.location.search)
			var choices = {}
			Object.keys(base).forEach(function (key) {
				choices[key] = params.get('cre_' + key) || params.getAll('cre_' + key + '[]').join(',')
			})
			return choices
		}

		function isBrowsing(choices) {
			return !Object.keys(choices).some(function (key) { return key !== 'sort' && choices[key] })
		}

		/** Make every control show the reader's choices. */
		function show() {
			;[input, finder].forEach(function (field) {
				if (field && field.value.trim() !== state.q) field.value = state.q
			})
			if (find) find.querySelector('.cre-ri-find-open').toggleAttribute('data-on', !!state.q)
			if (sort) sort.value = state.sort
			root.querySelector('.cre-ri-bar').querySelectorAll('[data-cre-clear]').forEach(function (link) { link.hidden = isBrowsing(state) })
			root.querySelectorAll('[data-cre-picker]').forEach(pills)
			if (!panel) return
			var count = 0
			panel.querySelectorAll('input').forEach(function (field) {
				var key = field.name.replace(/^cre_|\[\]$/g, '')
				field.checked = state[key].split(',').indexOf(field.value) >= 0
				if (field.checked && field.value) count++
			})
			opener.toggleAttribute('data-count', count > 0)
			if (count) opener.dataset.count = count
		}

		/**
		 * Show picked ingredients at once, before the recipes with them are here.
		 * What the server answers takes the place of all of this.
		 */
		function pills(picker) {
			var key = picker.dataset.crePicker
			var part = root.querySelector('[data-cre-part="' + key + '"]')
			var template = picker.querySelector('template')
			if (!part || !template) return
			var picks = state[key].split(',').filter(Boolean)
			var last = null

			part.querySelectorAll('.cre-ri-tag').forEach(function (tag) {
				var value = tag.value.slice(key.length + 1)
				var at = picks.indexOf(value)
				// Out of sight, but it keeps the focus until the answer says where that goes.
				tag.classList.toggle('is-gone', at < 0)
				if (at >= 0) picks.splice(at, 1)
				last = tag
			})
			picks.forEach(function (value) {
				var tag = template.content.firstElementChild.cloneNode(true)
				var name = names[value] || value.replace(/-/g, ' ')
				tag.value = key + ':' + value
				tag.setAttribute('aria-label', tag.getAttribute('aria-label').replace('%s', function () { return name }))
				tag.firstChild.data = tag.firstChild.data.replace('%s', function () { return name })
				tag.classList.add('is-waiting')
				if (last) last.after(tag)
				else part.prepend(tag)
				last = tag
			})

			var taken = (state.with + ',' + state.without).split(',')
			var full = state.with.split(',').length >= Number(picker.dataset.max)
			part.querySelectorAll('.cre-ri-add').forEach(function (add) {
				add.classList.toggle('is-gone', full || taken.indexOf(add.value.slice(key.length + 1)) >= 0)
			})
		}

		/** Changed back before the answer came: only what the server drew is left. */
		function unpicked() {
			root.querySelectorAll('.cre-ri-tag.is-waiting').forEach(function (tag) {
				var had = tag === document.activeElement
				tag.remove()
				if (had) (root.querySelector('.cre-ri-add[value="' + CSS.escape(tag.value) + '"]') || results).focus({ preventScroll: true })
			})
		}

		/** The filters in the panel, all off. */
		function unfiltered() {
			var changes = {}
			panel.querySelectorAll('input').forEach(function (field) { changes[field.name.replace(/^cre_|\[\]$/g, '')] = '' })
			return changes
		}

		/**
		 * @param {Object} changes Choices to change.
		 * @param {Object} options history: 'push', 'replace' or ''. move: go to the top of the new results, 'look' without taking the focus there.
		 */
		function choose(changes, options) {
			// A new choice starts from its first page.
			state = Object.assign({}, state, { page: '' }, changes)
			clearTimeout(timer)
			show()
			if (request) request.abort()
			request = null
			var choices = Object.assign({}, state)
			var wanted = query(choices)
			if (wanted === shown) {
				results.removeAttribute('aria-busy')
				unpicked()
				return options.move ? arrive(options.move) : undefined
			}
			// The recipes to browse are only on a page that started with them.
			if (isBrowsing(choices) && root.dataset.browses && !browse.length) return window.location.assign(address(choices))

			var current = (request = new AbortController())
			var url = new URL(root.dataset.endpoint)
			Object.keys(choices).forEach(function (key) {
				if (choices[key]) url.searchParams.set(key, choices[key])
			})
			if (root.dataset.design) url.searchParams.set('design', root.dataset.design)
			results.setAttribute('aria-busy', 'true')

			fetch(url, { signal: current.signal, credentials: 'omit' })
				.then(function (response) {
					if (!response.ok) throw new Error(String(response.status))
					return response.json()
				})
				.then(function (data) {
					if (current !== request) return
					request = null
					shown = wanted
					// A shorter list would pull up what is below it before the scroll gets there.
					if (options.move) results.style.minHeight = results.offsetHeight + 'px'
					draw(data, choices)
					if (options.history) window.history[options.history + 'State']({ creRi: true }, '', address(choices))
					if (options.move) {
						arrive(options.move)
						results.style.minHeight = ''
					}
				})
				.catch(function (error) {
					if (error.name === 'AbortError' || current !== request) return
					// Blocked route or lost connection: let the page itself do the search.
					window.location.assign(address(choices))
				})
		}

		function arrive(how) {
			var chosen = root.querySelector('.cre-ri-chosen')
			var top = chosen && chosen.firstElementChild ? chosen : root.querySelector('.cre-ri-bar')
			if (how !== 'look') results.focus({ preventScroll: true })
			root.dispatchEvent(new CustomEvent('cre-ri-land', { detail: top }))
			// The recipes just changed: there is nothing to glide past.
			top.scrollIntoView({ block: 'start', behavior: 'instant' })
		}

		function draw(data, choices) {
			var active = document.activeElement
			var held = root.contains(active) ? active : null
			var key = held && held.name === 'cre_set' ? held.value : ''
			var place = held && held.closest('[data-cre-part]') && held.dataset.creGo
			var browsing = isBrowsing(choices)

			results.innerHTML = data.html
			status.textContent = data.status
			if (dialog && dialog.open) said.textContent = data.status
			results.removeAttribute('aria-busy')
			Object.keys(data.parts).forEach(function (name) {
				var part = root.querySelector('[data-cre-part="' + name + '"]')
				if (!part) return
				var scrolled = part.firstElementChild ? part.firstElementChild.scrollLeft : 0
				part.innerHTML = data.parts[name]
				if (scrolled && part.firstElementChild) part.firstElementChild.scrollLeft = scrolled
			})
			browse.forEach(function (piece) { piece.hidden = !browsing })

			if (panel) {
				panel.querySelector('.cre-ri-show').textContent = data.show
				panel.querySelectorAll('[data-cre-n]').forEach(function (number) {
					var field = number.parentNode.querySelector('input')
					var count = data.counts[number.dataset.creN] || 0
					number.textContent = count.toLocaleString(document.documentElement.lang || undefined)
					field.disabled = !count && !field.checked
				})
			}

			// Fetched links don't know which page they're on.
			root.querySelectorAll('[data-cre-page]').forEach(function (link) {
				link.href = address(Object.assign({}, choices, { page: link.dataset.crePage }))
			})
			root.querySelectorAll('[data-cre-go]').forEach(function (link) {
				link.href = address(target(link))
			})
			root.querySelectorAll('[data-cre-clear]').forEach(function (link) {
				link.href = address(link.dataset.creClear ? Object.assign({}, choices, { page: '' }, unfiltered()) : base)
			})

			// The pressed button was replaced, or is gone.
			if (key) {
				var again = Array.from(root.querySelectorAll('[name=cre_set]')).find(function (button) { return button.value === key && !button.disabled })
				var picker = root.querySelector('[data-cre-picker="' + key.split(':')[0] + '"] input')
				;(again || (picker && picker.offsetParent ? picker : results)).focus({ preventScroll: true })
			}
			if (typeof place === 'string') {
				var link = Array.from(root.querySelectorAll('[data-cre-part] [data-cre-go]')).find(function (other) { return other.dataset.creGo === place })
				;(link || results).focus({ preventScroll: true })
			}
			root.dispatchEvent(new CustomEvent('cre-ri-drawn'))
		}

		/** Where a link such as "See all" leads. */
		function target(link) {
			var choices = Object.assign({}, state, { page: '' })
			new URLSearchParams(link.dataset.creGo).forEach(function (value, key) { choices[key] = value })
			return choices
		}

		function toggle(key, value) {
			var list = state[key].split(',').filter(Boolean)
			var at = list.indexOf(value)
			var changes = {}
			if (!value) list = []
			else if (at >= 0) list.splice(at, 1)
			else list = LISTS.indexOf(key) >= 0 ? list.concat(value) : [value]
			changes[key] = list.join(',')
			return changes
		}

		/** The panel moves into a dialog while open, and back beside the results after. */
		function open() {
			if (!dialog) {
				dialog = document.createElement('dialog')
				dialog.className = 'cre-ri-dialog'
				dialog.setAttribute('aria-label', panel.getAttribute('aria-label'))
				var close = document.createElement('button')
				close.type = 'button'
				close.className = 'cre-ri-close'
				close.setAttribute('aria-label', root.dataset.close)
				close.textContent = '×'
				// The page's own count can't be heard while the dialog is open.
				said = document.createElement('div')
				said.className = 'cre-ri-sr'
				said.setAttribute('role', 'status')
				dialog.append(close, said)
				dialog.addEventListener('close', function () {
					root.querySelector('.cre-ri-layout').prepend(panel)
					opener.focus({ preventScroll: true })
				})
				dialog.addEventListener('click', function (event) {
					if (event.target === dialog || event.target === close) dialog.close()
				})
				root.append(dialog)
			}
			dialog.append(panel)
			dialog.showModal()
		}

		form.addEventListener('submit', function (event) {
			event.preventDefault()
			if (dialog && dialog.open) dialog.close()
			choose({ q: input.value.trim() }, { history: 'push' })
		})

		root.addEventListener('change', function (event) {
			var field = event.target
			if (field === sort) choose({ sort: field.value }, { history: 'push' })
			else if (panel && panel.contains(field)) {
				var key = field.name.replace(/^cre_|\[\]$/g, '')
				choose(field.type === 'radio' ? { time: field.value } : toggle(key, field.value), { history: 'push' })
			}
		})

		function typing(field, move) {
			field.addEventListener('input', function () {
				clearTimeout(timer)
				timer = setTimeout(function () {
					var text = field.value.trim()
					// One letter matches nearly everything.
					if (text.length !== 1 && text !== state.q) choose({ q: text }, { history: 'replace', move: move })
				}, TYPING_DELAY)
			})
		}
		typing(input)

		if (find) {
			var follower = find.parentNode
			var glass = find.querySelector('.cre-ri-find-open')
			var expand = function (on) {
				follower.classList.toggle('is-finding', on)
				glass.setAttribute('aria-expanded', String(on))
			}
			typing(finder, 'look')
			glass.addEventListener('click', function () {
				expand(true)
				finder.focus({ preventScroll: true })
				finder.select()
			})
			find.querySelector('.cre-ri-find-close').addEventListener('click', function () {
				expand(false)
				glass.focus({ preventScroll: true })
			})
			finder.addEventListener('keydown', function (event) {
				if (event.isComposing) return
				if (event.key === 'Enter') {
					event.preventDefault()
					choose({ q: finder.value.trim() }, { history: 'push', move: true })
				} else if (event.key === 'Escape' && follower.classList.contains('is-finding')) {
					event.preventDefault()
					expand(false)
					glass.focus({ preventScroll: true })
				} else if (event.key === 'Escape' && finder.value) {
					event.preventDefault()
					choose({ q: '' }, { history: 'replace', move: 'look' })
				}
			})
			find.addEventListener('focusout', function (event) {
				// Not when only the window lost it.
				if (!find.contains(event.relatedTarget) && document.activeElement !== finder) expand(false)
			})
		}

		root.addEventListener('click', function (event) {
			var button = event.target.closest('[name=cre_set]')
			if (button) {
				event.preventDefault()
				var at = button.value.indexOf(':')
				var key = button.value.slice(0, at)
				if (button.classList.contains('cre-ri-add')) names[button.value.slice(at + 1)] = button.textContent.replace(/^\+ /, '')
				choose(toggle(key, button.value.slice(at + 1)), { history: 'push' })
				return
			}
			var link = event.target.closest('a')
			if (!link || event.defaultPrevented || event.button || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return
			if (link.dataset.crePage) {
				event.preventDefault()
				choose({ page: link.dataset.crePage }, { history: 'push', move: true })
			} else if ('creGo' in link.dataset) {
				event.preventDefault()
				choose(target(link), { history: 'push', move: !link.closest('[data-cre-part]') })
			} else if ('creClear' in link.dataset) {
				event.preventDefault()
				if (link.dataset.creClear) return choose(unfiltered(), { history: 'push' })
				choose(Object.assign({}, base, { sort: state.sort }), { history: 'push' })
				input.focus({ preventScroll: true })
			}
		})

		// Before themes that scroll to where every "#" link leads: this one opens a window.
		if (opener) {
			root.addEventListener('click', function (event) {
				if (!opener.contains(event.target) || event.button || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return
				event.preventDefault()
				event.stopPropagation()
				open()
			}, true)
		}

		root.querySelectorAll('[data-cre-picker]').forEach(function (picker) {
			suggest(picker, root.dataset.endpoint.replace(/\/recipe-index(?=[/?&]|$)/, '/recipe-index/ingredients'), function () { return state }, function (key, name) {
				names[key] = name
				var changes = toggle(picker.dataset.crePicker, key)
				// Having it and leaving it out can't both be.
				var other = picker.dataset.crePicker === 'with' ? 'without' : 'with'
				if (state[other].split(',').indexOf(key) >= 0) Object.assign(changes, toggle(other, key))
				choose(changes, { history: 'push' })
			})
		})

		window.addEventListener('popstate', function () {
			choose(fromAddress(), {})
		})

		// Browsers put old values back into forms on reload and Back; the results follow the address.
		show()
	}

	/**
	 * Suggestions under an ingredient box, following the ARIA combobox pattern.
	 *
	 * @param {Element} picker Holds the box and its button.
	 * @param {string} endpoint Where the ingredients come from.
	 * @param {Function} chosen Gives the reader's choices.
	 * @param {Function} pick Called with an ingredient's key and name.
	 */
	function suggest(picker, endpoint, chosen, pick) {
		var input = picker.querySelector('input')
		var list = document.createElement('ul')
		var at = -1
		// The last press was on the list.
		var pressed = false
		list.className = 'cre-ri-suggestions'
		list.id = input.id + '-list'
		list.hidden = true
		list.setAttribute('role', 'listbox')
		list.setAttribute('aria-label', picker.querySelector('label').textContent)
		picker.append(list)
		input.setAttribute('role', 'combobox')
		input.setAttribute('aria-autocomplete', 'list')
		input.setAttribute('aria-controls', list.id)
		input.setAttribute('aria-expanded', 'false')

		function plain(text) {
			return text.normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase()
		}

		function close() {
			list.hidden = true
			pressed = false
			at = -1
			input.setAttribute('aria-expanded', 'false')
			input.removeAttribute('aria-activedescendant')
		}

		function mark(next) {
			at = next
			Array.from(list.children).forEach(function (item, index) { item.setAttribute('aria-selected', String(index === at)) })
			if (list.children[at]) input.setAttribute('aria-activedescendant', list.children[at].id)
		}

		function taken() {
			return chosen()[picker.dataset.crePicker].split(',').filter(Boolean)
		}

		/** Every word typed starts a word of the name; names that start with it come first. */
		function matches(all, text) {
			var words = plain(text).split(/[\s,-]+/).filter(Boolean)
			var have = taken()
			if (have.length >= Number(picker.dataset.max)) return []
			var found = words.length ? all.filter(function (item) {
				var name = ' ' + plain(item[1]) + ' ' + item[0].replace(/-/g, ' ') + ' ' + item[3] + ' '
				return have.indexOf(item[0]) < 0 && words.every(function (word) {
					// "Onions" is onion too.
					return name.indexOf(' ' + word) >= 0 || [[/s$/, ''], [/es$/, ''], [/ies$/, 'y']].some(function (rule) {
						return rule[0].test(word) && name.indexOf(' ' + word.replace(rule[0], rule[1]) + ' ') >= 0
					})
				})
			}) : []
			function first(item) { return plain(item[1]).indexOf(words[0].replace(/s$/, '')) === 0 ? 0 : 1 }
			return found.sort(function (a, b) { return first(a) - first(b) || b[2] - a[2] }).slice(0, SUGGESTIONS)
		}

		function draw() {
			return ingredients(endpoint).then(function (all) {
				if (!input.value.trim() || document.activeElement !== input) return close()
				var found = matches(all, input.value)
				list.textContent = ''
				found.forEach(function (item, index) {
					var row = document.createElement('li')
					row.id = list.id + index
					row.setAttribute('role', 'option')
					row.dataset.key = item[0]
					row.textContent = item[1]
					list.append(row)
				})
				if (!found.length) {
					var none = document.createElement('li')
					none.setAttribute('role', 'option')
					none.setAttribute('aria-disabled', 'true')
					none.id = list.id + '0'
					none.textContent = taken().length >= Number(picker.dataset.max) ? picker.dataset.full : picker.dataset.none
					list.append(none)
				}
				list.hidden = false
				input.setAttribute('aria-expanded', 'true')
				mark(0)
			})
		}

		/** Add what is typed. Without the list, the server works out what it names. */
		function add() {
			draw().then(function () { take(list.children[at]) }, function () {
				var url = new URL(window.location.href)
				var name = 'cre_' + picker.dataset.crePicker
				url.searchParams.delete(name + '[]')
				url.searchParams.delete('cre_page')
				url.searchParams.set(name, taken().concat(input.value.trim()).join(','))
				window.location.assign(url)
			})
		}

		function take(row) {
			if (!row || !row.dataset.key) return
			input.value = ''
			close()
			pick(row.dataset.key, row.textContent)
		}

		input.addEventListener('focus', function () { ingredients(endpoint).catch(function () {}) })
		input.addEventListener('input', function () { pressed = false; draw().catch(function () {}) })
		// Safari on iPhone can take the focus from the box before a tap on the list counts.
		input.addEventListener('blur', function () { if (!pressed) close() })
		document.addEventListener('pointerdown', function (event) {
			pressed = list.contains(event.target)
			if (!pressed && document.activeElement !== input) close()
		}, true)
		// It turned out to be a scroll.
		list.addEventListener('pointercancel', function () {
			pressed = false
			if (document.activeElement !== input) close()
		})
		input.addEventListener('keydown', function (event) {
			pressed = false
			if (event.isComposing) return
			var count = list.children.length
			if (event.key === 'Enter' && input.value.trim()) {
				event.preventDefault()
				if (list.hidden) add()
				else take(list.children[at])
			} else if (list.hidden) return
			else if (event.key === 'Escape') {
				event.preventDefault()
				close()
			} else if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
				event.preventDefault()
				mark((at + (event.key === 'ArrowDown' ? 1 : count - 1)) % count)
			}
		})
		// Keeps the focus in the box. Not on pointerdown: in WebKit that can cost the tap its click.
		list.addEventListener('mousedown', function (event) { event.preventDefault() })
		list.addEventListener('click', function (event) { take(event.target.closest('li')) })
		picker.querySelector('button').addEventListener('click', function (event) {
			if (!input.value.trim()) {
				event.preventDefault()
				return input.focus()
			}
			event.preventDefault()
			input.focus()
			add()
		})
	}

	/** Every ingredient on the site, fetched once. */
	var fetched = null
	function ingredients(endpoint) {
		fetched = fetched || fetch(endpoint, { credentials: 'omit' }).then(function (response) {
			if (!response.ok) throw new Error(String(response.status))
			return response.json()
		})
		fetched.catch(function () { fetched = null })
		return fetched
	}

	/**
	 * Where the page is free under everything kept at the top of the window:
	 * the theme's header, WordPress's toolbar, or a bar of recommended posts
	 * that comes and goes. The same goes for what is kept at the bottom, such as an ad.
	 *
	 * @param {Element} root The index, which doesn't count.
	 * @param {DOMRect} box  What has to stay clear of those.
	 * @param {boolean} [low] Measure from the bottom of the window up.
	 */
	function edge(root, box, low) {
		var tall = window.innerHeight
		var most = tall * 0.45
		var x = Math.min(window.innerWidth - 1, Math.max(0, box.left) + box.width / 2)
		var bottom = 0

		function hits(from, y) {
			return from.elementsFromPoint(x, low ? tall - y : y).reduce(function (all, element) {
				// A shadow root also answers with what is outside it.
				if (element.getRootNode() !== from || root.contains(element)) return all
				// Such bars often keep to themselves in one.
				return all.concat(element.shadowRoot ? hits(element.shadowRoot, y) : [], element)
			}, [])
		}

		/** Far side of the fixed thing this belongs to; 0 when it scrolls with the page. */
		function fixed(element, y) {
			var part = 0
			for (; element && element !== document.body && element !== document.documentElement; element = element.parentElement || (element.getRootNode().host)) {
				if (element.contains(root)) return 0
				var place = element.getBoundingClientRect()
				var near = low ? tall - place.bottom : place.top
				var far = low ? tall - place.top : place.bottom
				var fits = near <= y && far > y && place.height <= most && place.width >= box.width / 2
				var position = getComputedStyle(element).position
				if (position === 'fixed' || position === 'sticky') return fits ? far : part
				if (fits) part = Math.max(part, far)
			}
			return 0
		}

		function under(y) {
			return hits(document, y).reduce(function (lowest, element) { return Math.max(lowest, fixed(element, y)) }, 0)
		}

		for (var i = 0; i < 6; i++) {
			// One can hang under the other, with a sliver between them.
			var next = bottom ? under(bottom + 1) || under(bottom + 6) : under(1) || under(14) || under(40)
			if (next <= bottom || next > most) break
			bottom = next
		}
		return bottom
	}

	/** The menu's line of courses stays in view with a search, and marks the course being read. */
	function follow(root) {
		var line = root.querySelector('.cre-ri-follow')
		if (!line || !('IntersectionObserver' in window)) return
		var names = line.querySelector('.cre-ri-names')
		var still = window.matchMedia('(prefers-reduced-motion: reduce)')
		var sections = []
		var marked = null
		var top = -1
		var under = -1
		// Lowest it has been: what a jump up may bring back.
		var lowest = 0
		var landing = null
		// The course jumped to, until the reader moves on.
		var aim = null
		var aimed = 0
		var frame = 0
		var until = 0
		var poll = 0

		function mark(id) {
			if (id === marked) return
			marked = id
			names.querySelectorAll('a[href^="#"]').forEach(function (link) {
				var on = link.getAttribute('href') === '#' + id
				link.toggleAttribute('aria-current', on)
				if (!on) return
				link.setAttribute('aria-current', 'true')
				var list = names.firstElementChild
				list.scrollLeft = link.offsetLeft - list.offsetLeft - 24
			})
		}

		function room(from) {
			// The browser adds what the theme already leaves for its own header.
			var left = parseFloat(getComputedStyle(document.documentElement).scrollPaddingTop) || 0
			var next = Math.max(0, from + line.offsetHeight + 16 - left)
			if (next === under) return
			under = next
			root.style.setProperty('--cre-ri-under', under + 'px')
		}

		/** @return {boolean} Whether something moved. */
		function place() {
			if (!line.classList.contains('is-stuck')) return false
			var box = line.getBoundingClientRect()
			var free = edge(root, box)
			var isFixed = box.top <= Math.max(top, 0) + 1
			var before = top
			// What comes in at once slides in here, and this with it.
			top = top < 0 || !isFixed || still.matches || Math.abs(free - top) < 2 ? free : top + (free - top) * 0.35
			if (top !== before) line.style.setProperty('--cre-ri-top', top + 'px')
			lowest = Math.max(lowest, free)
			if (!landing) room(free)
			if (isFixed) paint(root)
			line.classList.toggle('is-fixed', isFixed)

			var reading = sections[0]
			sections.forEach(function (section) {
				if (section.getBoundingClientRect().top < top + box.height + 80) reading = section
			})
			if (landing) aimed = window.scrollY
			else if (Math.abs(window.scrollY - aimed) > 4) aim = null
			if (reading) mark((aim || reading).id)
			// A bar that comes in while the reader is still where they jumped to.
			if (aim && !landing && top > before) land(aim)
			return top !== before
		}

		/** A bar that shows up after a jump would cover what the reader jumped to. */
		function settle(now) {
			if (window.scrollY !== landing.y) {
				landing.y = window.scrollY
				landing.since = now
			} else if (now - landing.since > 120) {
				var covered = top + line.offsetHeight - landing.target.getBoundingClientRect().top
				if (covered > 1) window.scrollBy({ top: -covered, behavior: 'instant' })
			}
			if (now > landing.until) landing = null
		}

		function step(now) {
			frame = 0
			if (place()) until = Math.max(until, now + 300)
			if (landing) settle(now)
			if (now < until || landing) frame = requestAnimationFrame(step)
		}

		function wake() {
			until = performance.now() + 700
			frame = frame || requestAnimationFrame(step)
		}

		function land(target) {
			aim = sections.indexOf(target) < 0 ? null : target
			landing = { target: target, y: window.scrollY, since: performance.now(), until: performance.now() + 1600 }
			room(target.getBoundingClientRect().top < 0 ? lowest : Math.max(0, top))
			wake()
		}

		function watch() {
			sections = Array.from(root.querySelectorAll('.cre-ri-section'))
			marked = null
			// Once it follows, it keeps following: a search from it can leave a single course.
			if (sections.length > 1) {
				line.classList.add('is-stuck')
				line.querySelector('.cre-ri-find').hidden = false
			}
			place()
			wake()
		}

		names.addEventListener('click', function (event) {
			var link = event.target.closest('a[href^="#"]')
			var target = link && document.getElementById(link.getAttribute('href').slice(1))
			if (target) land(target)
		})
		root.addEventListener('cre-ri-land', function (event) { land(event.detail) })
		root.addEventListener('cre-ri-drawn', watch)
		;['wheel', 'touchmove', 'keydown'].forEach(function (name) {
			window.addEventListener(name, function () { landing = null }, { passive: true })
		})
		window.addEventListener('scroll', wake, { passive: true })
		window.addEventListener('resize', wake)
		// Such bars also come and go while nobody scrolls.
		new IntersectionObserver(function (entries) {
			clearInterval(poll)
			if (entries[entries.length - 1].isIntersecting) poll = setInterval(function () { if (!frame && place()) wake() }, 250)
		}).observe(root)

		watch()
		var linked = /^#cre-ri-course-\d+$/.test(window.location.hash) && document.getElementById(window.location.hash.slice(1))
		if (linked) land(linked)
	}

	/** Filters beside the results stay in view, between what is kept at the top and the bottom of the window. */
	function keep(root) {
		var panel = root.classList.contains('cre-ri-has-side') && root.querySelector('.cre-ri-panel')
		if (!panel || !('IntersectionObserver' in window)) return
		var frame = 0
		var until = 0
		var poll = 0
		panel.classList.add('is-kept')

		function place() {
			// Not beside the results in a narrow block, or while open as a window.
			if (getComputedStyle(panel).position !== 'sticky') return
			var box = panel.getBoundingClientRect()
			panel.style.setProperty('--cre-ri-over', edge(root, box) + 'px')
			panel.style.setProperty('--cre-ri-below', edge(root, box, true) + 'px')
		}

		function step(now) {
			place()
			frame = now < until ? requestAnimationFrame(step) : 0
		}

		function wake() {
			until = performance.now() + 700
			frame = frame || requestAnimationFrame(step)
		}

		window.addEventListener('scroll', wake, { passive: true })
		window.addEventListener('resize', wake)
		// Bars and ads also come and go while nobody scrolls.
		new IntersectionObserver(function (entries) {
			clearInterval(poll)
			if (entries[entries.length - 1].isIntersecting) poll = setInterval(function () { if (!frame) place() }, 250)
		}).observe(root)
		wake()
	}

	/**
	 * What gives the block its background, and the color seen there, for the
	 * parts that cover something else. See-through colors are mixed with what is behind them.
	 */
	function backdrop(element) {
		var first = null
		var layers = []
		var seen = 'Canvas'
		for (; element; element = element.parentElement) {
			var color = getComputedStyle(element).backgroundColor
			// "rgba(1, 2, 3, 0.5)" or "oklch(1 2 3 / 0.5)"
			var parts = color.match(/^rgba\((.+), ([\d.]+)\)$/) || color.match(/^(.+) \/ ([\d.]+)\)$/)
			if (color === 'transparent' || (parts && !Number(parts[2]))) continue
			first = first || element
			if (!parts) {
				seen = color
				break
			}
			layers.unshift([color.indexOf('rgba') ? parts[1] + ')' : 'rgb(' + parts[1] + ')', parts[2] * 100])
		}
		return {
			color: layers.reduce(function (under, layer) { return 'color-mix(in srgb, ' + layer[0] + ' ' + layer[1] + '%, ' + under + ')' }, seen),
			element: first || document.documentElement,
		}
	}

	/** Themes with a dark mode change that color while the page is open. */
	function paint(root) {
		var behind = backdrop(root)
		if (root.style.getPropertyValue('--cre-ri-page') !== behind.color) root.style.setProperty('--cre-ri-page', behind.color)
		return behind
	}

	/** Some themes put the page in a box, and run wide blocks to its very edge. */
	function box(root, element) {
		function look() {
			var around = element.getBoundingClientRect()
			var isBox = around.width < document.documentElement.clientWidth - 1
			root.classList.toggle('cre-ri-boxed', isBox && root.getBoundingClientRect().left - around.left < 16)
		}
		window.addEventListener('resize', look)
		look()
	}

	document.querySelectorAll('[data-cre-ri]').forEach(function (root) {
		box(root, paint(root).element)
		// Before the suggestions or the filters open.
		;['focusin', 'pointerdown'].forEach(function (name) { root.addEventListener(name, function () { paint(root) }) })
		start(root)
		follow(root)
		keep(root)
	})
})()
