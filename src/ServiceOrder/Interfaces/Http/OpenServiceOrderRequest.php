<?php

declare(strict_types=1);

namespace Oficina\ServiceOrder\Interfaces\Http;

use Illuminate\Foundation\Http\FormRequest;
use Oficina\ServiceOrder\Application\CustomerData;
use Oficina\ServiceOrder\Application\OpenServiceOrderInput;
use Oficina\ServiceOrder\Application\VehicleData;

/**
 * Validação de formato da abertura da OS (cliente, veículo, serviços e peças em uma chamada).
 * Regras de negócio (documento válido, estoque, serviço ativo, dono do veículo) ficam no domínio/aplicação.
 */
final class OpenServiceOrderRequest extends FormRequest
{
    public const int MAX_SERVICES = 20;

    public const int MAX_PARTS = 50;

    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            /** CPF ou CNPJ do cliente, com ou sem máscara. @example 529.982.247-25 */
            'customer.document' => ['required_without:document', 'string', 'max:20'],
            /** Obrigatório só se o CPF/CNPJ ainda não estiver cadastrado. @example Maria Silva */
            'customer.name' => ['nullable', 'string', 'max:150'],
            /** Obrigatório só se o CPF/CNPJ ainda não estiver cadastrado. @example maria@example.com */
            'customer.email' => ['nullable', 'string', 'email', 'max:150'],
            /** @example 11987654321 */
            'customer.phone' => ['nullable', 'string', 'max:20'],
            /** Forma curta (compatível com a Fase 1): só o CPF/CNPJ de um cliente já cadastrado. */
            'document' => ['required_without:customer.document', 'string', 'max:20'],
            /** @example ABC1D23 */
            'vehicle.license_plate' => ['required', 'string', 'max:10'],
            /** Obrigatório só se a placa ainda não estiver cadastrada. @example Fiat */
            'vehicle.brand' => ['nullable', 'string', 'max:50'],
            /** @example Argo */
            'vehicle.model' => ['nullable', 'string', 'max:50'],
            /** @example 2022 */
            'vehicle.year' => ['nullable', 'integer', 'min:1900', 'max:2100'],
            'vehicle.color' => ['nullable', 'string', 'max:30'],
            'vehicle.mileage' => ['nullable', 'integer', 'min:0'],
            /** Ids de serviços do catálogo (preço congelado na abertura). */
            'services' => ['sometimes', 'array', 'max:'.self::MAX_SERVICES],
            'services.*' => ['required', 'uuid', 'distinct:ignore_case'],
            /** Peças/insumos do estoque; sem saldo disponível, a abertura inteira é recusada (422). */
            'parts' => ['sometimes', 'array', 'max:'.self::MAX_PARTS],
            'parts.*.inventory_item_id' => ['required', 'uuid', 'distinct:ignore_case'],
            /** @example 4.5 */
            'parts.*.quantity' => ['required', 'numeric', 'gt:0', 'decimal:0,3'],
        ];
    }

    public function toInput(): OpenServiceOrderInput
    {
        return new OpenServiceOrderInput(
            $this->customerData(),
            $this->vehicleData(),
            array_values(array_map('strval', (array) $this->validated('services', []))),
            array_values(array_map(static fn (array $part): array => [
                'inventory_item_id' => (string) $part['inventory_item_id'],
                'quantity' => (string) $part['quantity'],
            ], (array) $this->validated('parts', []))),
        );
    }

    private function customerData(): CustomerData
    {
        /** @var array{document?: string, name?: string|null, email?: string|null, phone?: string|null} $customer */
        $customer = (array) $this->validated('customer', []);

        return new CustomerData(
            document: (string) ($customer['document'] ?? $this->validated('document')),
            name: isset($customer['name']) ? (string) $customer['name'] : null,
            email: isset($customer['email']) ? (string) $customer['email'] : null,
            phone: isset($customer['phone']) ? (string) $customer['phone'] : null,
        );
    }

    private function vehicleData(): VehicleData
    {
        /** @var array{license_plate: string, brand?: string|null, model?: string|null, year?: int|string|null, color?: string|null, mileage?: int|string|null} $vehicle */
        $vehicle = $this->validated('vehicle');

        return new VehicleData(
            licensePlate: (string) $vehicle['license_plate'],
            brand: isset($vehicle['brand']) ? (string) $vehicle['brand'] : null,
            model: isset($vehicle['model']) ? (string) $vehicle['model'] : null,
            year: isset($vehicle['year']) ? (int) $vehicle['year'] : null,
            color: isset($vehicle['color']) ? (string) $vehicle['color'] : null,
            mileage: isset($vehicle['mileage']) ? (int) $vehicle['mileage'] : null,
        );
    }
}
