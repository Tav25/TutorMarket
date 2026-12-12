(() => {
    const form=document.getElementById('tcs-register-form');
    if (!form) return;
    const role=form.elements.namedItem('role');
    const telegram=form.querySelector('[data-tutor-telegram]');
    const nickname=form.elements.namedItem('telegram_nick');
    const update=()=>{const tutor=role.value==='tutor';telegram.hidden=!tutor;nickname.disabled=!tutor;};
    role.addEventListener('change',update);update();
    document.querySelector('.tcs-register-errors')?.focus();
})();
