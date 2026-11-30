<?php

namespace App\Livewire\Forms;

use App\Models\DiagnosticCampaign;
use App\Reports\ReportScope;
use Closure;
use Illuminate\Validation\Rule;
use Livewire\Form;

class ReportForm extends Form
{
    public string $code = 'L1';

    /** Empty for every product: allowed for the maps of the whole estate (L1, L3). */
    public string $product_id = '';

    /** Empty for every customer (of the product, when one is chosen). */
    public string $customer_id = '';

    /** Required for L4, which reports on one diagnostic campaign. */
    public string $campaign_id = '';

    /** Required for L7, which reports on one refactoring strategy. */
    public string $strategy_id = '';

    /**
     * @return list<string>
     */
    public static function exportableCodes(): array
    {
        /** @var array<string, array{builder: ?string}> $deliverables */
        $deliverables = config('reports.deliverables');

        return array_keys(array_filter($deliverables, fn (array $deliverable): bool => $deliverable['builder'] !== null));
    }

    /**
     * @return array<string, list<mixed>>
     */
    protected function rules(): array
    {
        return [
            'code' => ['required', Rule::in(self::exportableCodes())],
            'product_id' => [Rule::requiredIf(! $this->allowsAllProducts()), 'nullable', 'integer', Rule::exists('products', 'id')],
            'customer_id' => [
                'nullable', 'integer',
                Rule::exists('versions', 'customer_id')
                    ->when($this->product_id !== '', fn ($rule) => $rule->where('product_id', $this->product_id))
                    ->whereNull('archived_at'),
            ],
            'campaign_id' => [
                Rule::requiredIf($this->code === 'L4'), 'nullable', 'integer',
                function (string $attribute, mixed $value, Closure $fail): void {
                    $belongs = DiagnosticCampaign::query()->whereKey($value)
                        ->whereHas('repository.version', fn ($query) => $query->where('product_id', $this->product_id))->exists();
                    if (! $belongs) {
                        $fail('Cette campagne ne porte pas sur un dépôt de ce produit.');
                    }
                },
            ],
            'strategy_id' => [
                Rule::requiredIf($this->code === 'L7'), 'nullable', 'integer',
                Rule::exists('refactoring_strategies', 'id')->where('product_id', $this->product_id)->whereNull('archived_at'),
            ],
        ];
    }

    /** L1 and L3 map every product unless one is chosen; the other deliverables are per product. */
    public function allowsAllProducts(): bool
    {
        return in_array($this->code, ['L1', 'L3'], true);
    }

    /**
     * @return array<string, string>
     */
    protected function messages(): array
    {
        return [
            'product_id.required' => 'Choisissez le produit : ce livrable se génère pour un produit.',
            'customer_id.exists' => $this->product_id !== '' ? 'Ce client n’a pas de version active de ce produit.' : 'Ce client n’a pas de version active.',
            'campaign_id.required' => 'Choisissez la campagne de diagnostic : L4 porte sur un dépôt à un commit.',
            'strategy_id.required' => 'Choisissez la stratégie de refactoring à exporter.',
            'strategy_id.exists' => 'Cette stratégie n’appartient pas à ce produit.',
        ];
    }

    /**
     * @return array{code: string, scope: ReportScope}
     */
    public function data(): array
    {
        $this->validate();

        return [
            'code' => $this->code,
            // L4: the campaign determines the repository, hence the customer.
            'scope' => match ($this->code) {
                'L4' => new ReportScope((int) $this->product_id, null, (int) $this->campaign_id),
                'L7' => new ReportScope((int) $this->product_id, null, null, (int) $this->strategy_id),
                default => new ReportScope(
                    $this->product_id !== '' ? (int) $this->product_id : null,
                    $this->customer_id !== '' ? (int) $this->customer_id : null,
                ),
            },
        ];
    }
}
