for (const form of document.querySelectorAll('form[data-bvn-action]')) {
  let attempt = null;
  const button = form.querySelector('button[type="submit"]');
  const feedback = form.querySelector('.bvn-feedback');
  form.addEventListener('submit', async (event) => {
    event.preventDefault();
    const input = Object.fromEntries(new FormData(form));
    if (attempt?.bvn !== input.bvn) attempt = { bvn: input.bvn, id: crypto.randomUUID() };
    button.disabled = true;
    feedback.textContent = 'Checking BVN…';
    try {
      const response = await fetch('../inc/index.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': input.csrf_token },
        body: JSON.stringify({ action: form.dataset.bvnAction, bvn: input.bvn, pin: input.pin, request_id: attempt.id }),
      });
      const result = await response.json();
      if (result.success && /^slip\/bvn_pdf\.php\?verification_id=[1-9]\d*$/.test(result.pdf_url)) {
        attempt = null;
        form.reset();
        feedback.textContent = 'BVN slip is ready.';
        window.location.assign(result.pdf_url.replace('bvn_pdf.php', 'bvn.php'));
        return;
      }
      if (!result.pending && response.status < 500) attempt = null;
      feedback.textContent = result.message || 'The BVN lookup could not be completed.';
    } catch {
      feedback.textContent = 'Connection interrupted. Submit the same lookup again to check its result.';
    } finally {
      button.disabled = false;
    }
  });
}
