document.addEventListener('change', (event) => {
    if (!event.target.classList.contains('select-all')) return;
    event.target.closest('form').querySelectorAll('input[name="ids[]"]').forEach((checkbox) => {
        checkbox.checked = event.target.checked;
    });
});

document.addEventListener('click', (event) => {
    const button = event.target.closest('button');
    const action = button?.value || button?.form?.querySelector('input[name="action"]')?.value;
    if (['delete', 'delete_user', 'delete_role'].includes(action)) {
        if (!window.confirm('Are you sure you want to delete the selected records?')) event.preventDefault();
    }
});
