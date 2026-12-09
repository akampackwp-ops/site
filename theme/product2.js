document.querySelectorAll('.faq-item > button').forEach(button => {
  button.addEventListener('click', () => {
    const answer = button.nextElementSibling;
    const expanded = button.getAttribute('aria-expanded') === 'true';
    button.setAttribute('aria-expanded', String(!expanded));
    answer.hidden = expanded;
    const mark = button.querySelector('b');
    if (mark) mark.textContent = expanded ? '+' : '−';
  });
});