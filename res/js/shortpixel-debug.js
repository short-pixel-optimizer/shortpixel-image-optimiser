'use strict';
// Debug window for the edit-media screen. Plain JavaScript, no jQuery.
//
// A link `<a class="debugModal" data-modal="<id>">` opens a modal that holds a copy of
// the `.content` of the element with that id. The modal is dragged by its header and
// closes on the close button, a click on the overlay, or Escape.

// Keys of the unfolded debug rows, kept in a cookie for one day.
var ShortPixelDebugOpenRows = {
	cookieName: 'spio_debug_open',

	read: function() {
		var match = document.cookie.match(new RegExp('(?:^|;\\s*)' + this.cookieName + '=([^;]*)'));
		if (null === match || '' === match[1])
			return [];

		return decodeURIComponent(match[1]).split(',').filter(function(key) { return key !== ''; });
	},

	write: function(keys) {
		document.cookie = this.cookieName + '=' + encodeURIComponent(keys.join(',')) + '; max-age=86400; path=/; SameSite=Lax';
	},

	// Opens / folds the rows inside element to match the cookie.
	apply: function(element) {
		var keys = this.read();
		element.querySelectorAll('details.debug-collapsible').forEach(function(details) {
			details.open = (keys.indexOf(details.getAttribute('data-debug-key')) !== -1);
		});
	},
};

var ShortPixelDebugModal = function()
{
	this.parent = '#wpbody'; // the modal is written to this element.
	this.currentModal = null;
	this.overlay = null;
	this.setWidth = false;
	this.setHeight = false;

	this.keyPressHandler = this.keyPressHandler.bind(this);
	this.checkResize = this.checkResize.bind(this);
	this.close = this.close.bind(this);
};

ShortPixelDebugModal.prototype.init = function()
{
	document.addEventListener('click', function(event) {
		var target = event.target.closest('.debugModal');
		if (null === target)
			return;

		event.preventDefault();
		this.buildModal(target);
	}.bind(this));

	window.addEventListener('resize', this.checkResize);
};

ShortPixelDebugModal.prototype.get = function()
{
	return this.currentModal;
};

// Builds the modal from the hidden data element the link points to.
ShortPixelDebugModal.prototype.buildModal = function(target)
{
	var id = target.getAttribute('data-modal');
	var data = document.getElementById(id);
	if (null === data)
		return;

	this.setWidth = (data.hasAttribute('data-width')) ? data.getAttribute('data-width') : false;
	this.setHeight = (data.hasAttribute('data-height')) ? data.getAttribute('data-height') : false;

	var content = data.querySelector('.content');

	this.newModal(id);
	this.setContent((null !== content) ? content.innerHTML : '');
	this.show();
};

ShortPixelDebugModal.prototype.newModal = function(id)
{
	if (null !== this.currentModal)
		this.close();

	var modal = document.createElement('div');
	modal.className = 'debug-modal ' + id;
	modal.innerHTML = '<div class="modal_header">' +
			'<div class="modal_close dashicons dashicons-no"></div><h3 class="modal_title">Debug</h3>' +
		'</div>' +
		'<div class="inner modal_content"></div>';

	var parent = document.querySelector(this.parent);
	if (null === parent)
		parent = document.body; // fallback in case of interrupting page builders

	parent.appendChild(modal);
	this.currentModal = modal;

	modal.querySelector('.modal_close').addEventListener('click', this.close, { once: true });
	this.makeDraggable(modal, modal.querySelector('.modal_header'));

	return this;
};

/* Sets the content of the modal. Do not run this function after adding controls.
 * @param string HTML content of the modal
 */
ShortPixelDebugModal.prototype.setContent = function(content)
{
	var modalContent = this.currentModal.querySelector('.modal_content');
	modalContent.innerHTML = content;
	ShortPixelDebugOpenRows.apply(modalContent);
};

ShortPixelDebugModal.prototype.show = function()
{
	var modal = this.currentModal;
	var content = modal.querySelector('.modal_content');

	this.removeOverlay();
	this.writeOverlay();
	modal.style.display = 'flex';

	if (false !== this.setWidth)
		modal.style.width = this.setWidth + 'px';
	if (false !== this.setHeight)
		modal.style.height = this.setHeight + 'px';

	// Near the top of the screen, so the modal can grow downwards when rows unfold;
	// past max-height the content area scrolls (CSS: flex column, .modal_content scrolls).
	var windowHeight = window.innerHeight;
	var top = Math.max(32, Math.round(windowHeight * 0.05)); // 32: below the admin bar
	var left = Math.max(0, (window.innerWidth - modal.offsetWidth) / 2);

	modal.style.left = left + 'px';
	modal.style.top = top + 'px';
	modal.style.maxHeight = (windowHeight - top - 20) + 'px';

	this.overlay.style.display = 'block';
	document.body.classList.add('shortpixel-modal-active', 'debug-modal-active');

	document.removeEventListener('keydown', this.keyPressHandler);
	document.addEventListener('keydown', this.keyPressHandler);

	// Focus the scrolling element, so Page Up / Down, arrows, Home / End scroll the modal.
	content.setAttribute('tabindex', '-1');
	content.focus({ preventScroll: true });
};

ShortPixelDebugModal.prototype.keyPressHandler = function(event)
{
	if ('Escape' === event.key)
		this.close();
};

ShortPixelDebugModal.prototype.checkResize = function()
{
	if (null === this.currentModal)
		return;

	// redo sizes, repaint.
	this.currentModal.removeAttribute('style');

	this.show();
};

ShortPixelDebugModal.prototype.close = function()
{
	if (null === this.currentModal)
		return;

	this.currentModal.dispatchEvent(new CustomEvent('modal_close', { detail: this }));
	this.currentModal.remove();
	this.currentModal = null;

	this.removeOverlay();
	document.body.classList.remove('shortpixel-modal-active', 'debug-modal-active');
	document.removeEventListener('keydown', this.keyPressHandler);
};

ShortPixelDebugModal.prototype.writeOverlay = function()
{
	var parent = document.querySelector(this.parent) || document.body;

	this.overlay = document.createElement('div');
	this.overlay.className = 'debugModal_overlay';
	this.overlay.addEventListener('click', this.close);
	parent.appendChild(this.overlay);
};

ShortPixelDebugModal.prototype.removeOverlay = function()
{
	document.querySelectorAll('.debugModal_overlay').forEach(function(overlay) {
		overlay.remove();
	});
	this.overlay = null;
};

// Moves the modal while the header is dragged (replaces jQuery UI draggable).
ShortPixelDebugModal.prototype.makeDraggable = function(modal, handle)
{
	var startX, startY, startLeft, startTop;

	var onMove = function(event) {
		modal.style.left = (startLeft + event.clientX - startX) + 'px';
		modal.style.top = (startTop + event.clientY - startY) + 'px';
	};

	var onUp = function(event) {
		handle.releasePointerCapture(event.pointerId);
		handle.removeEventListener('pointermove', onMove);
		handle.removeEventListener('pointerup', onUp);
		handle.removeEventListener('pointercancel', onUp);
	};

	handle.addEventListener('pointerdown', function(event) {
		if (0 !== event.button || null !== event.target.closest('.modal_close'))
			return;

		event.preventDefault(); // no text selection while dragging
		startX = event.clientX;
		startY = event.clientY;
		var rect = modal.getBoundingClientRect(); // the modal is position: fixed
		startLeft = rect.left;
		startTop = rect.top;

		handle.setPointerCapture(event.pointerId);
		handle.addEventListener('pointermove', onMove);
		handle.addEventListener('pointerup', onUp);
		handle.addEventListener('pointercancel', onUp);
	});
};

// init() only listens on document and window, so it does not wait for the DOM.
var shortpixelDebug = new ShortPixelDebugModal();
shortpixelDebug.init();

/* Folded debug rows (<details class="debug-collapsible">) open and close without JS.
 * The keys of the open rows are kept in the spio_debug_open cookie (one day): PHP renders
 * them open on the next page load (EditMediaViewController::getDebugOpenKeys()), and the
 * modal applies them to its copy of the rows each time it opens, so reopening the window
 * without a reload shows the same selection.
 * 'toggle' does not bubble, hence the capture listener.
 */
document.addEventListener('toggle', function(event) {
	var details = event.target;
	if (! details.classList || ! details.classList.contains('debug-collapsible'))
		return;

	var key = details.getAttribute('data-debug-key');
	var keys = ShortPixelDebugOpenRows.read().filter(function(openKey) { return openKey !== key; });
	if (true === details.open)
		keys.push(key);

	ShortPixelDebugOpenRows.write(keys);
}, true);
