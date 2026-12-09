document.querySelectorAll('.product-page .faq-item > h3 > button').forEach(button => {
  const answerId = button.getAttribute('aria-controls');
  const answer = answerId ? document.getElementById(answerId) : null;
  if (!answer) return;

  button.addEventListener('click', () => {
    const expanded = button.getAttribute('aria-expanded') === 'true';
    button.setAttribute('aria-expanded', String(!expanded));
    answer.hidden = expanded;
    const mark = button.querySelector('b');
    if (mark) mark.textContent = expanded ? '+' : '−';
  });
});