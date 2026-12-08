<?php

declare(strict_types=1);

namespace Voltix\Suppliers;

use PDO;
use Voltix\Auth\ActorGuard;
use Voltix\Auth\Authorization;
use Voltix\Database\Transaction;
use Voltix\Http\ApiException;
use Voltix\Modules\ModuleSupport;

final class SupplierService
{
    public function __construct(private readonly PDO $connection, private readonly SupplierRepository $suppliers)
    {
    }

    public function list(array $actor, array $query): array
    {
        Authorization::requireAccess($actor, ['supplier:read']);
        $result = $this->suppliers->list(SupplierInput::filters($query));
        $result['items'] = array_map($this->format(...), $result['items']);
        return $result;
    }

    public function get(array $actor, string $id): array
    {
        Authorization::requireAccess($actor, ['supplier:read']);
        $row = $this->suppliers->find(ModuleSupport::positiveId($id));
        if ($row === null) {
            throw new ApiException(404, 'NOT_FOUND', 'Supplier not found.');
        }
        return $this->format($row);
    }

    public function create(array $actor, array $input): array
    {
        Authorization::requireAccess($actor, ['supplier:write']);
        $fields = SupplierInput::fields($input, true);
        $id = Transaction::run($this->connection, function () use ($actor, $fields): string {
            ActorGuard::require($this->connection, $actor, ['supplier:write']);
            return $this->suppliers->create($fields);
        });
        return $this->get($actor, $id);
    }

    public function update(array $actor, string $id, array $input): array
    {
        Authorization::requireAccess($actor, ['supplier:write']);
        $id = ModuleSupport::positiveId($id);
        $fields = SupplierInput::fields($input, false);
        $updated = Transaction::run($this->connection, function () use ($actor, $id, $fields): bool {
            ActorGuard::require($this->connection, $actor, ['supplier:write']);
            return $this->suppliers->update($id, $fields);
        });
        if (!$updated) {
            throw new ApiException(404, 'NOT_FOUND', 'Supplier not found.');
        }
        return $this->get($actor, $id);
    }

    public function delete(array $actor, string $id): array
    {
        Authorization::requireAccess($actor, ['supplier:delete']);
        $id = ModuleSupport::positiveId($id);
        $deleted = Transaction::run($this->connection, function () use ($actor, $id): bool {
            ActorGuard::require($this->connection, $actor, ['supplier:delete']);
            return $this->suppliers->delete($id);
        });
        if (!$deleted) {
            throw new ApiException(404, 'NOT_FOUND', 'Supplier not found.');
        }
        return ['deleted' => true, 'id' => $id];
    }

    public function submitPublic(array $input): array
    {
        $fields = SupplierInput::publicRequest($input);
        $row = Transaction::run($this->connection, function () use ($fields): array {
            $statement = $this->connection->prepare('INSERT INTO voltix.supplier_requests
                (request_type, company_name, contact_person, email, phone, address, notes, product_name,
                 category_name, quantity, offered_unit_price_egp, expected_delivery_date)
                VALUES (:request_type, :company_name, :contact_person, :email, :phone, :address, :notes,
                    :product_name, :category_name, :quantity, :offered_unit_price_egp, :expected_delivery_date)
                RETURNING id, request_code, status, submitted_at');
            ModuleSupport::execute($statement, $fields);
            return $statement->fetch();
        });
        return ['request_code' => $row['request_code'], 'status' => $row['status'], 'submitted_at' => ModuleSupport::timestamp($row['submitted_at'])];
    }

    public function requests(array $actor, array $query): array
    {
        Authorization::requireAccess($actor, ['supplier:write']);
        \Voltix\Validation\Validator::only($query, ['q', 'status', 'request_type', 'page', 'per_page']);
        $filters = [
            'page' => \Voltix\Validation\Validator::integer($query['page'] ?? 1, 'page', 1, 1000000),
            'per_page' => \Voltix\Validation\Validator::integer($query['per_page'] ?? 25, 'per_page', 1, 100),
        ];
        if (array_key_exists('q', $query)) {
            $filters['q'] = \Voltix\Validation\Validator::text($query['q'], 'q', 200, false);
        }
        if (array_key_exists('status', $query)) {
            $filters['status'] = \Voltix\Validation\Validator::choice($query['status'], 'status', ['Pending', 'Approved', 'Rejected']);
        }
        if (array_key_exists('request_type', $query)) {
            $filters['request_type'] = \Voltix\Validation\Validator::choice($query['request_type'], 'request_type', ['supplier', 'products']);
        }
        $where = [];
        $parameters = [];
        foreach (['status', 'request_type'] as $field) {
            if (isset($filters[$field])) {
                $where[] = 'r.' . $field . ' = :' . $field;
                $parameters[$field] = $filters[$field];
            }
        }
        if (($filters['q'] ?? '') !== '') {
            $where[] = "(r.request_code ILIKE :q_code ESCAPE '!' OR r.company_name ILIKE :q_company ESCAPE '!' OR
                r.contact_person ILIKE :q_contact ESCAPE '!' OR r.email ILIKE :q_email ESCAPE '!')";
            $pattern = ModuleSupport::searchPattern($filters['q']);
            foreach (['q_code', 'q_company', 'q_contact', 'q_email'] as $field) {
                $parameters[$field] = $pattern;
            }
        }
        $clause = $where === [] ? '' : ' WHERE ' . implode(' AND ', $where);
        $count = $this->connection->prepare('SELECT count(*) FROM voltix.supplier_requests r' . $clause);
        $count->execute($parameters);
        $statement = $this->connection->prepare('SELECT r.id, r.request_code, r.request_type, r.company_name, r.contact_person,
                r.email, r.phone, r.address, r.notes, r.product_name, r.category_name, r.quantity,
                r.offered_unit_price_egp, r.expected_delivery_date, r.status, r.supplier_id, r.submitted_at,
                r.reviewed_at, r.reviewed_by_id FROM voltix.supplier_requests r' . $clause
            . ' ORDER BY r.submitted_at DESC, r.id DESC LIMIT :limit OFFSET :offset');
        foreach ($parameters as $name => $value) {
            $statement->bindValue(':' . $name, $value);
        }
        $statement->bindValue(':limit', $filters['per_page'], \PDO::PARAM_INT);
        $statement->bindValue(':offset', ($filters['page'] - 1) * $filters['per_page'], \PDO::PARAM_INT);
        $statement->execute();
        return ['items' => array_map($this->formatRequest(...), $statement->fetchAll()), 'page' => $filters['page'],
            'per_page' => $filters['per_page'], 'total' => (int) $count->fetchColumn()];
    }

    public function request(array $actor, string $id): array
    {
        Authorization::requireAccess($actor, ['supplier:write']);
        $row = $this->requestRow(ModuleSupport::positiveId($id));
        if ($row === null) {
            throw new ApiException(404, 'NOT_FOUND', 'Supplier request not found.');
        }
        return $this->formatRequest($row);
    }

    public function review(array $actor, string $id, array $input): array
    {
        Authorization::requireAccess($actor, ['supplier:write']);
        $requestId = ModuleSupport::positiveId($id);
        $review = SupplierInput::review($input);
        Transaction::run($this->connection, function () use ($actor, $requestId, $review): void {
            ActorGuard::require($this->connection, $actor, ['supplier:write']);
            $request = $this->requestRow($requestId, true);
            if ($request === null) {
                throw new ApiException(404, 'NOT_FOUND', 'Supplier request not found.');
            }
            if ($request['status'] !== 'Pending') {
                throw new ApiException(409, 'ALREADY_REVIEWED', 'This supplier request has already been reviewed.');
            }
            if ($review['decision'] === 'Rejected') {
                $this->updateReview($requestId, 'Rejected', null, (string) $actor['id']);
                return;
            }

            $supplierId = $review['supplier_id'];
            if ($supplierId !== null) {
                if ($this->suppliers->find($supplierId, true) === null) {
                    throw new ApiException(422, 'VALIDATION_ERROR', 'Check the submitted fields.', ['supplier_id' => 'Supplier not found.']);
                }
            } else {
                $candidates = $this->suppliers->candidates($request, true);
                if (count($candidates) > 1) {
                    throw new ApiException(409, 'AMBIGUOUS_SUPPLIER', 'Several suppliers match this request. Choose one explicitly.');
                }
                if (count($candidates) === 1) {
                    $supplierId = (string) $candidates[0]['id'];
                } else {
                    $supplierId = $this->suppliers->create([
                        'name' => $request['company_name'], 'contact_person' => $request['contact_person'],
                        'phone' => $request['phone'], 'email' => $request['email'], 'address' => $request['address'], 'status' => 'active',
                    ]);
                }
            }
            $this->updateReview($requestId, 'Approved', $supplierId, (string) $actor['id']);
        });

        $request = $this->requestRow($requestId);
        $supplier = $request !== null && $request['supplier_id'] !== null
            ? $this->suppliers->find((string) $request['supplier_id']) : null;
        return ['request' => $this->formatRequest($request), 'supplier' => $supplier === null ? null : $this->format($supplier)];
    }

    private function updateReview(string $id, string $status, ?string $supplierId, string $reviewerId): void
    {
        $statement = $this->connection->prepare('UPDATE voltix.supplier_requests SET status = :status,
            supplier_id = :supplier_id, reviewed_by_id = :reviewed_by_id WHERE id = :id');
        ModuleSupport::execute($statement, ['status' => $status, 'supplier_id' => $supplierId, 'reviewed_by_id' => $reviewerId, 'id' => $id]);
    }

    private function requestRow(string $id, bool $lock = false): ?array
    {
        $statement = $this->connection->prepare('SELECT id, request_code, request_type, company_name, contact_person,
                email, phone, address, notes, product_name, category_name, quantity, offered_unit_price_egp,
                expected_delivery_date, status, supplier_id, submitted_at, reviewed_at, reviewed_by_id
            FROM voltix.supplier_requests WHERE id = :id' . ($lock ? ' FOR UPDATE' : ''));
        $statement->execute(['id' => $id]);
        $row = $statement->fetch();
        return $row === false ? null : $row;
    }

    private function format(array $row): array
    {
        $result = ModuleSupport::publicRow($row, true, ['id', 'supplier_code', 'name', 'contact_person', 'phone', 'email', 'address', 'status', 'created_at', 'updated_at']);
        return $result;
    }

    private function formatRequest(array $row): array
    {
        $result = ModuleSupport::publicRow($row, true, ['id', 'request_code', 'request_type', 'company_name', 'contact_person', 'email',
            'phone', 'address', 'notes', 'product_name', 'category_name', 'quantity', 'offered_unit_price_egp',
            'expected_delivery_date', 'status', 'supplier_id', 'submitted_at', 'reviewed_at', 'reviewed_by_id']);
        foreach (['quantity'] as $field) {
            if ($result[$field] !== null) {
                $result[$field] = (int) $result[$field];
            }
        }
        if ($result['offered_unit_price_egp'] !== null) {
            $result['offered_unit_price_egp'] = $this->money($result['offered_unit_price_egp']);
        }
        return $result;
    }

    private function money(mixed $value): string
    {
        return ModuleSupport::money($value);
    }
}
