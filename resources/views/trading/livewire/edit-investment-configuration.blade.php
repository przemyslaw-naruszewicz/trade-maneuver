<div>
    <header class="page-header">
        <h1 class="page-title">Investment configuration</h1>
    </header>
    <form wire:submit="save">
        <input id="order-amount" wire:model="orderAmount">
        <input id="limit-price-tolerance" wire:model="limitPriceTolerance">
        <button type="submit">Save changes</button>
    </form>
</div>
