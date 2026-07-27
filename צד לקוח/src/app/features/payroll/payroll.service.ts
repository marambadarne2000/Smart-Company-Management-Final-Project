import { Injectable, inject } from '@angular/core';
import { HttpClient, HttpParams } from '@angular/common/http';
import { map, Observable } from 'rxjs';

export type EmployeeLite = {
  id: number;
  name: string;
  email: string;
};

export type AttendanceSummary = {
  total_days: number;
  total_hours: number;
  regular_hours: number;
  overtime_125_hours: number;
  overtime_150_hours: number;
  hourly_rate: number;
  regular_pay: number;
  overtime_125_pay: number;
  overtime_150_pay: number;
  estimated_pay: number;
  month: number;
  year: number;
};

export type PayrollCalcInput = {
  base: number;
  hourly_rate: number;
  overtime_125_hours: number;
  overtime_150_hours: number;
  allowances?: { key: string; label: string; amount: number }[];
  deductions?: { key: string; label: string; amount: number }[];
};

export type PayrollCalcResult = {
  gross: number;
  tax: number;
  otherDeductions: number;
  totalDeductions: number;
  net: number;
  items: {
    regular: {
      hours: number;
      rate: number;
      amount: number;
    };
    overtime125: {
      hours: number;
      rate: number;
      amount: number;
    } | null;
    overtime150: {
      hours: number;
      rate: number;
      amount: number;
    } | null;
    allowances: { key: string; label: string; amount: number }[];
    deductions: { key: string; label: string; amount: number }[];
    taxDetail: { bracket: string; amount: number }[];
  };
};

type ApiResp<T> = {
  ok: boolean;
  data: T;
  error?: {
    code?: string;
    message?: string;
  };
};

@Injectable({ providedIn: 'root' })
export class PayrollService {
  private http = inject(HttpClient);

  private base = '/api/payroll';
  private usersEndpoint = '/api/users/list.php';
  private attendanceEndpoint = '/api/admin/employees/attendance.php';

  listEmployees(): Observable<EmployeeLite[]> {
    const params = new HttpParams()
      .set('role', 'employee')
      .set('status', 'active');

    return this.http.get<any>(this.usersEndpoint, {
      params,
      withCredentials: true,
    }).pipe(
      map((response: any) => {
        const users =
          (Array.isArray(response) ? response : null) ??
          response?.data ??
          response?.users ??
          response?.items ??
          [];

        return (users as any[]).map((user: any) => ({
          id: Number(user.id),
          name: String(user.name ?? user.full_name ?? user.username ?? ''),
          email: String(user.email ?? ''),
        }));
      })
    );
  }

  getAttendanceSummary(
    employeeId: number,
    year: number,
    month: number
  ): Observable<AttendanceSummary> {
    const params = new HttpParams()
      .set('user_id', String(employeeId))
      .set('year', String(year))
      .set('month', String(month));

    return this.http.get<ApiResp<{ summary: AttendanceSummary }>>(
      this.attendanceEndpoint,
      {
        params,
        withCredentials: true,
      }
    ).pipe(
      map((response) => {
        if (!response.ok) {
          throw new Error(response.error?.message || 'Failed to load attendance');
        }

        return response.data.summary;
      })
    );
  }

  calculate(input: PayrollCalcInput): Observable<PayrollCalcResult> {
    return this.http.post<ApiResp<PayrollCalcResult>>(
      `${this.base}/calc.php`,
      input,
      { withCredentials: true }
    ).pipe(
      map((response) => {
        if (response?.ok === false) {
          throw new Error(response?.error?.message || 'Payroll calculation failed');
        }

        return response.data;
      })
    );
  }

  save(payload: {
    employee_id: number;
    period_year: number;
    period_month: number;
    result: PayrollCalcResult;
  }): Observable<boolean> {
    return this.http.post<ApiResp<{ id: number }>>(
      `${this.base}/save.php`,
      payload,
      { withCredentials: true }
    ).pipe(
      map((response) => !!(response?.ok || response?.data?.id))
    );
  }

  payslipUrl(employeeId: number, year: number, month: number): string {
    return `/api/payroll/payslip.php?user_id=${employeeId}&year=${year}&month=${month}`;
  }
}