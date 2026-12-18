(function () {
  'use strict';
  const digitMap = {'0':'۰','1':'۱','2':'۲','3':'۳','4':'۴','5':'۵','6':'۶','7':'۷','8':'۸','9':'۹'};
  const digits = value => String(value).replace(/[0-9]/g, d => digitMap[d]);
  const datePattern = /\b(20\d{2})-(\d{2})-(\d{2})(?:[ T](\d{2}):(\d{2})(?::(\d{2}))?)?\b/g;
  const dateFormatter = new Intl.DateTimeFormat('fa-IR-u-ca-persian', {
    calendar: 'persian', numberingSystem: 'arab', timeZone: 'Asia/Tehran',
    year: 'numeric', month: '2-digit', day: '2-digit'
  });
  const timeFormatter = new Intl.DateTimeFormat('fa-IR', {
    numberingSystem: 'arab', timeZone: 'Asia/Tehran',
    hour: '2-digit', minute: '2-digit', hourCycle: 'h23'
  });

  function localize(value) {
    return String(value).replace(datePattern, function (match, y, m, d, h, min, sec) {
      const instant = new Date(Date.UTC(+y, +m - 1, +d, +(h || 0), +(min || 0), +(sec || 0)) - 210 * 60000);
      if (Number.isNaN(instant.getTime())) return digits(match);
      let result = dateFormatter.format(instant).replace(/\u200e/g, '');
      if (h !== undefined) result += '، ' + timeFormatter.format(instant);
      return result;
    }).replace(/[0-9]/g, d => digitMap[d]);
  }

  const ignored = 'SCRIPT,STYLE,TEXTAREA,INPUT,SELECT,OPTION,CODE,PRE,KBD,SAMP';
  function updateText(node) {
    if (!node || !node.nodeValue || !/[0-9]/.test(node.nodeValue)) return;
    if (node.parentElement && node.parentElement.closest(ignored)) return;
    const next = localize(node.nodeValue);
    if (next !== node.nodeValue) node.nodeValue = next;
  }
  function updateAttributes(element) {
    if (!element || element.matches(ignored)) return;
    ['placeholder', 'title', 'aria-label'].forEach(function (name) {
      const value = element.getAttribute(name);
      if (value && /[0-9]/.test(value)) element.setAttribute(name, localize(value));
    });
  }
  function scan(root) {
    if (root.nodeType === Node.TEXT_NODE) { updateText(root); return; }
    if (root.nodeType !== Node.ELEMENT_NODE && root !== document) return;
    if (root.nodeType === Node.ELEMENT_NODE) updateAttributes(root);
    const walker = document.createTreeWalker(root, NodeFilter.SHOW_TEXT);
    let node;
    while ((node = walker.nextNode())) updateText(node);
    if (root.querySelectorAll) root.querySelectorAll('*').forEach(updateAttributes);
  }
  function start() {
    scan(document);
    const observer = new MutationObserver(function (records) {
      records.forEach(function (record) {
        if (record.type === 'characterData') updateText(record.target);
        else record.addedNodes.forEach(function (node) { scan(node); });
        if (record.type === 'attributes') updateAttributes(record.target);
      });
    });
    observer.observe(document.documentElement, {
      subtree: true, childList: true, characterData: true,
      attributes: true, attributeFilter: ['placeholder', 'title', 'aria-label']
    });
  }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start, {once:true});
  else start();
})();