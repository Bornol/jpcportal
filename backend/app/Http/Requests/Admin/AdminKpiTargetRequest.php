<?php

namespace App\Http\Requests\Admin;

use App\Services\Admin\AdminKpiTargetService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Validation for the Admin "Create / Edit KPI Target" form.
 *
 * The admin form speaks in institutional terms (department, academic year and
 * responsible head) rather than the raw `employee_targets` foreign keys. The
 * controller resolves those into `annual_plan_id` + `employee_id` through
 * {@see AdminKpiTargetService::resolveWriteContext()}.
 */
class AdminKpiTargetRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'title' => ['required', 'string', 'max:200'],
            'description' => ['nullable', 'string', 'max:2000'],
            'department_id' => ['required', 'integer', 'exists:departments,id'],
            'academic_year_id' => ['required', 'integer', 'exists:academic_years,id'],
            'target_value' => ['required', 'numeric', 'gt:0'],
            'target_unit' => ['required', 'string', 'max:50'],
            'start_date' => ['required', 'date'],
            'end_date' => ['required', 'date', 'after_or_equal:start_date'],
            'department_head_id' => ['required', 'integer', 'exists:employees,id'],
            'status' => ['sometimes', 'nullable', Rule::in([
                AdminKpiTargetService::STATUS_DRAFT,
                AdminKpiTargetService::STATUS_ACTIVE,
                AdminKpiTargetService::STATUS_COMPLETED,
            ])],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'title.required' => 'Enter a KPI title.',
            'department_id.required' => 'Select the department that owns this KPI.',
            'academic_year_id.required' => 'Select the academic year this KPI belongs to.',
            'target_value.required' => 'Enter a target value.',
            'target_value.gt' => 'The target value must be greater than zero.',
            'target_unit.required' => 'Enter the target unit (for example: reports, %, tasks).',
            'start_date.required' => 'Set the KPI start date.',
            'end_date.required' => 'Set the KPI due date.',
            'end_date.after_or_equal' => 'The due date cannot fall before the start date.',
            'department_head_id.required' => 'Select the responsible department head.',
        ];
    }
}
