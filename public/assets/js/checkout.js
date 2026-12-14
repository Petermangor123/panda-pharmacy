function updatePlaceButton() {
    var button = document.querySelector('.checkout-place');
    var mobileMoney = document.getElementById('pay-paystack');
    if (button === null) {
        return;
    }
    button.textContent = mobileMoney !== null && mobileMoney.checked
        ? 'Place order & Pay with card or Mobile Money'
        : 'Place order';
}

document.querySelectorAll('input[name="fulfilment"], input[name="payment_method"]').forEach(function (input) {
    input.addEventListener('change', function () {
        updatePlaceButton();
        if (input.name === 'fulfilment' && input.checked) {
            var delivery = input.value === 'delivery';
            ['summary-fee', 'summary-total'].forEach(function (id) {
                var node = document.getElementById(id);
                if (node === null) {
                    return;
                }
                node.textContent = node.getAttribute(delivery ? 'data-delivery' : 'data-collection');
            });
        }
        var note = document.getElementById('cash-delivery-note');
        var collection = document.getElementById('fulfilment-collection');
        var cash = document.getElementById('pay-cash_on_delivery');
        if (note !== null) {
            note.hidden = !(collection !== null && collection.checked && cash !== null && cash.checked);
        }
    });
});

document.querySelectorAll('input[name="fulfilment"]').forEach(function (input) {
    input.dispatchEvent(new Event('change'));
});
updatePlaceButton();
