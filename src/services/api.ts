import axios, { AxiosInstance, AxiosError, InternalAxiosRequestConfig } from 'axios';
import type { LandingContent } from '@/types/landing';
import type { NewsPayload } from '@/types/news';

const API_BASE_URL = process.env.NEXT_PUBLIC_API_URL || 'http://localhost:8000/api';

/**
 * Derive the backend base URL (without /api) from NEXT_PUBLIC_API_URL.
 * Forces HTTPS when page is served over HTTPS to avoid mixed content blocking.
 * Returns empty string if API URL is relative or not set.
 */
function getBackendBaseUrl(): string {
  const apiUrl = process.env.NEXT_PUBLIC_API_URL || '';
  if (apiUrl.startsWith('http')) {
    let baseUrl = apiUrl.replace(/\/api\/?$/, '');
    
    // Force HTTPS if current page is served over HTTPS (avoid mixed content)
    if (typeof window !== 'undefined' && window.location.protocol === 'https:') {
      baseUrl = baseUrl.replace(/^http:/, 'https:');
    }
    
    return baseUrl;
  }
  return '';
}

/**
 * Convert storage paths to accessible URLs.
 * Prefers direct backend URL (from NEXT_PUBLIC_API_URL) for reliability,
 * falls back to /storage/ proxy path (Vercel rewrite) if API URL is relative.
 * Also converts http:// to https:// when page is served over HTTPS (avoid mixed content).
 */
export function getSecureFileUrl(url: string | undefined | null): string {
  if (!url) return '';
  
  // Force HTTPS if current page is served over HTTPS (avoid mixed content blocking)
  const forceHttps = (u: string): string => {
    if (typeof window !== 'undefined' && window.location.protocol === 'https:') {
      return u.replace(/^http:\/\//i, 'https://');
    }
    return u;
  };
  
  // Already a full URL.
  // If it contains /storage/, normalize to backend storage path so legacy hosts
  // (e.g. localhost) do not break when opened from another domain.
  if (url.startsWith('http://') || url.startsWith('https://')) {
    const storageMatch = url.match(/\/storage\/(.+)/);
    if (storageMatch && storageMatch[1]) {
      const normalizedRelative = storageMatch[1]
        .replace(/\\/g, '/')
        .replace(/^storage\//, '')
        .replace(/^\/+/, '');
      const backendBase = getBackendBaseUrl();
      if (backendBase) {
        return `${backendBase}/storage/${normalizedRelative}`;
      }
      return `/storage/${normalizedRelative}`;
    }
    return forceHttps(url);
  }

  // Extract the relative storage path
  let relativePath: string;
  if (url.startsWith('/storage/')) {
    relativePath = url.slice('/storage/'.length);
  } else if (url.startsWith('storage/')) {
    relativePath = url.slice('storage/'.length);
  } else {
    const storageMatch = url.match(/\/storage\/(.+)/);
    if (storageMatch) {
      relativePath = storageMatch[1];
    } else if (!url.startsWith('/')) {
      // Relative path like "question-images/img.jpg"
      relativePath = url;
    } else {
      return url;
    }
  }

  relativePath = relativePath.replace(/\\/g, '/').replace(/^storage\//, '').replace(/^\/+/, '');

  // Prefer direct backend URL for reliability (bypasses Vercel rewrite)
  const backendBase = getBackendBaseUrl();
  if (backendBase) {
    return `${backendBase}/storage/${relativePath}`;
  }

  // Fallback: use /storage/ proxy path (requires BACKEND_URL rewrite on Vercel)
  return `/storage/${relativePath}`;
}

// Create axios instance
const api: AxiosInstance = axios.create({
  baseURL: API_BASE_URL,
  headers: {
    'Content-Type': 'application/json',
    'Accept': 'application/json',
  },
  timeout: 60000, // Increased to 60 seconds for slow connections
});

// Retry configuration
const MAX_RETRIES = 2;
const RETRY_DELAY = 1000; // 1 second

// Helper function to delay
const delay = (ms: number) => new Promise(resolve => setTimeout(resolve, ms));

function emitForceLogoutEvent(reason: 'blocked' | 'session_expired' | 'removed_by_admin', message: string) {
  if (typeof window === 'undefined') return;

  window.dispatchEvent(
    new CustomEvent('lms:force-logout', {
      detail: {
        reason,
        message,
      },
    })
  );
}

// Request interceptor - add auth token & fix FormData Content-Type
api.interceptors.request.use(
  (config: InternalAxiosRequestConfig) => {
    if (typeof window !== 'undefined') {
      const token = localStorage.getItem('token');
      if (token && config.headers) {
        config.headers.Authorization = `Bearer ${token}`;
      }
    }
    // When sending FormData, delete Content-Type so browser sets
    // multipart/form-data with correct boundary automatically
    if (config.data instanceof FormData) {
      delete config.headers['Content-Type'];
    }
    return config;
  },
  (error: AxiosError) => {
    return Promise.reject(error);
  }
);

// Response interceptor - handle errors with retry logic
api.interceptors.response.use(
  (response) => response,
  async (error: AxiosError) => {
    const config = error.config as InternalAxiosRequestConfig & { _retryCount?: number };
    const status = error.response?.status;
    const responseData = error.response?.data as { message?: string; error_code?: string } | undefined;
    const errorCode = responseData?.error_code;
    const isBlockedAccount = status === 403 && errorCode === 'ACCOUNT_BLOCKED';
    const isUnauthenticated = status === 401;
    const requestUrl = config?.url || '';
    const isAuthEndpointRequest =
      requestUrl.includes('/login') ||
      requestUrl.includes('/logout') ||
      requestUrl.includes('/forgot-password') ||
      requestUrl.includes('/reset-password');
    
    // Don't retry if no config or if it's a 401/403 error
    if (!config || isUnauthenticated || status === 403) {
      if (typeof window !== 'undefined' && !isAuthEndpointRequest) {
        const hasToken = !!localStorage.getItem('token');

        if (isBlockedAccount && hasToken) {
          emitForceLogoutEvent('blocked', responseData?.message || 'Akun Anda telah diblokir oleh sistem.');
        } else if (isUnauthenticated && hasToken) {
          emitForceLogoutEvent('session_expired', 'Sesi Anda berakhir. Silakan login kembali.');
        }
      }
      return Promise.reject(error);
    }

    // Initialize retry count
    config._retryCount = config._retryCount || 0;

    // Check if we should retry (network errors or timeout)
    const shouldRetry = 
      config._retryCount < MAX_RETRIES && 
      (error.code === 'ECONNABORTED' || error.code === 'ERR_NETWORK' || !error.response);

    if (shouldRetry) {
      config._retryCount += 1;
      await delay(RETRY_DELAY * config._retryCount);
      return api(config);
    }

    return Promise.reject(error);
  }
);

export default api;

// Auth API
export const authAPI = {
  login: (login: string, password: string, force?: boolean) =>
    api.post('/login', { login, password, ...(force ? { force: true } : {}) }),
  
  logout: () =>
    api.post('/logout'),
  
  me: () =>
    api.get('/me'),
  
  register: (data: {
    name: string;
    email: string;
    password: string;
    role: string;
    class_id?: number;
  }) => api.post('/register', data),

  forgotPassword: (email: string, contact?: { contact_type?: string; contact_value?: string; nama?: string }) =>
    api.post('/forgot-password', { email, ...contact }),

  resetPassword: (data: { token: string; email: string; password: string; password_confirmation: string }) =>
    api.post('/reset-password', data),
};

// User API
export const userAPI = {
  getAll: (params?: { 
    role?: string; 
    class_id?: number | string; 
    page?: number; 
    per_page?: number; 
    search?: string; 
    status?: string; 
    sort_by?: string; 
    sort_order?: string; 
    ids_only?: boolean; 
  }) =>
    api.get('/users', { params }),
  
  getById: (id: number) =>
    api.get(`/users/${id}`),
  
  create: (data: Partial<{
    name: string;
    email: string;
    password: string;
    role: string;
    class_id: number;
  }>) => api.post('/users', data),
  
  update: (id: number, data: Partial<{
    name: string;
    email: string;
    role: string;
    class_id: number;
  }>) => api.put(`/users/${id}`, data),
  
  delete: (id: number) =>
    api.delete(`/users/${id}`),

  bulkDeleteByFilter: (params: { role?: string; class_id?: string | number }) =>
    api.delete('/users/bulk-delete-by-filter', { params }),
  
  resetPassword: (id: number, newPassword: string) =>
    api.post(`/users/${id}/reset-password`, { new_password: newPassword }),
  
  clearNomorTes: (classId?: number) =>
    api.delete('/users/nomor-tes/clear', { params: classId ? { class_id: classId } : undefined }),

  normalizeNomorTes: (classId?: number) =>
    api.post('/users/nomor-tes/normalize', classId ? { class_id: classId } : {}),

  importNomorTes: (file: File) => {
    const formData = new FormData();
    formData.append('import_file', file);
    return api.post('/users/nomor-tes/import', formData, {
      headers: { 'Content-Type': 'multipart/form-data' },
    });
  },

  // Student blocking
  toggleBlock: (id: number, isBlocked: boolean, reason?: string) =>
    api.post(`/users/${id}/toggle-block`, { is_blocked: isBlocked, reason }),
  
  getBlockedStudents: (params?: { class_id?: number; search?: string; page?: number; per_page?: number }) =>
    api.get('/students/blocked', { params }),
  
  bulkToggleBlock: (userIds: number[], isBlocked: boolean, reason?: string) =>
    api.post('/students/bulk-toggle-block', { user_ids: userIds, is_blocked: isBlocked, reason }),

  toggleBlockAllStudents: (isBlocked: boolean, reason?: string) =>
    api.post('/students/toggle-block-all', { is_blocked: isBlocked, reason }),

  toggleBlockStudentsByClass: (classId: number, isBlocked: boolean, reason?: string) =>
    api.post('/students/toggle-block-by-class', { class_id: classId, is_blocked: isBlocked, reason }),

  toggleBlockStudentsByGrade: (gradeLevel: string, isBlocked: boolean, reason?: string) =>
    api.post('/students/toggle-block-by-grade', { grade_level: gradeLevel, is_blocked: isBlocked, reason }),

  importPreview: (file: File, academic_year?: string) => {
    const formData = new FormData();
    formData.append('import_file', file);
    if (academic_year) {
      formData.append('academic_year', academic_year);
    }
    return api.post('/users/import/preview', formData, {
      headers: { 'Content-Type': 'multipart/form-data' },
      timeout: 120000,
    });
  },

  importConfirm: (previewToken: string) =>
    api.post('/users/import/confirm', { preview_token: previewToken }),

  downloadImportTemplate: (format: 'xlsx' | 'csv') =>
    api.get('/users/import-template', { params: { format }, responseType: 'blob', timeout: 120000 }),

  exportData: (params?: { format?: 'xlsx' | 'csv'; role?: string; class_id?: number | string }) =>
    api.get('/users/export', { params, responseType: 'blob', timeout: 120000 }),
};

// Class API
export const classAPI = {
  getAll: (params?: { include_inactive?: boolean; only_inactive?: boolean; academic_year?: string; grade_level?: string }) =>
    api.get('/classes', { params }),
  
  getById: (id: number) =>
    api.get(`/classes/${id}`),
  
  create: (data: { name: string; grade?: string; grade_level?: string; academic_year: string; is_active?: boolean; wali_kelas_id?: number | null }) =>
    api.post('/classes', data),
  
  update: (id: number, data: Partial<{ name: string; grade?: string; grade_level?: string; academic_year: string; is_active?: boolean; wali_kelas_id?: number | null }>) =>
    api.put(`/classes/${id}`, data),
  
  delete: (id: number) =>
    api.delete(`/classes/${id}`),
  
  getStudents: (id: number) =>
    api.get(`/classes/${id}/students`),

  importPreview: (file: File) => {
    const formData = new FormData();
    formData.append('import_file', file);
    return api.post('/classes/import/preview', formData, {
      headers: { 'Content-Type': 'multipart/form-data' },
      timeout: 120000,
    });
  },

  importConfirm: (previewToken: string) =>
    api.post('/classes/import/confirm', { preview_token: previewToken }),

  exportData: (params?: { format?: 'xlsx' | 'csv'; grade_level?: string; include_inactive?: boolean; only_inactive?: boolean }) =>
    api.get('/classes/export', { params, responseType: 'blob', timeout: 120000 }),

  promoteAcademicYear: (data: {
    from_academic_year: string;
    to_academic_year: string;
    effective_date?: string;
    archive_from_classes?: boolean;
    mappings: Array<{ from_class_id: number; to_class_id: number | null }>;
  }) =>
    api.post('/classes/promote', data),

  getRollingTemplate: (fromAcademicYear: string) =>
    api.get('/classes/rolling-template', {
      params: { from_academic_year: fromAcademicYear },
      responseType: 'blob',
    }),

  rollingPreview: (file: File, fromYear: string, toYear: string) => {
    const formData = new FormData();
    formData.append('import_file', file);
    formData.append('from_academic_year', fromYear);
    formData.append('to_academic_year', toYear);
    return api.post('/classes/rolling-preview', formData, {
      headers: { 'Content-Type': 'multipart/form-data' },
      timeout: 120000,
    });
  },

  rollingConfirm: (previewToken: string, effectiveDate?: string) =>
    api.post('/classes/rolling-confirm', {
      preview_token: previewToken,
      effective_date: effectiveDate,
    }),

  getRollingStudents: (fromAcademicYear: string) =>
    api.get('/classes/rolling-students', {
      params: { from_academic_year: fromAcademicYear },
    }),

  rollingManualSubmit: (data: {
    from_academic_year: string;
    to_academic_year: string;
    effective_date?: string;
    assignments: Array<{ student_id: number; to_class_id: number | null }>;
  }) => api.post('/classes/rolling-manual', data),
};

const buildFacilityFormData = (
  data: {
    name: string;
    description?: string;
    display_order?: number;
    is_active: boolean;
  },
  photos?: File[]
) => {
  const formData = new FormData();
  formData.append('name', data.name);
  if (data.description !== undefined) formData.append('description', data.description);
  if (typeof data.display_order === 'number') {
    formData.append('display_order', String(data.display_order));
  }
  formData.append('is_active', data.is_active ? '1' : '0');
  (photos || []).forEach((file) => {
    formData.append('photos[]', file);
  });
  return formData;
};

const buildLandingPageFormData = (
  content: LandingContent,
  media?: {
    logo?: File | null;
    hero_background?: File | null;
    hero_video?: File | null;
  }
) => {
  const formData = new FormData();
  formData.append('content', JSON.stringify(content));
  if (media?.logo) formData.append('logo', media.logo);
  if (media?.hero_background) formData.append('hero_background', media.hero_background);
  if (media?.hero_video) formData.append('hero_video', media.hero_video);
  return formData;
};

const buildNewsFormData = (data: Partial<NewsPayload>, image?: File | null) => {
  const formData = new FormData();
  if (data.title !== undefined) formData.append('title', data.title);
  if (data.category !== undefined) formData.append('category', data.category);
  if (data.excerpt !== undefined) formData.append('excerpt', data.excerpt || '');
  if (data.content !== undefined) formData.append('content', data.content || '');
  if (data.is_featured !== undefined) {
    formData.append('is_featured', data.is_featured ? '1' : '0');
  }
  if (data.is_published !== undefined) {
    formData.append('is_published', data.is_published ? '1' : '0');
  }
  if (data.remove_image !== undefined) {
    formData.append('remove_image', data.remove_image ? '1' : '0');
  }
  if (image) formData.append('image', image);
  return formData;
};

// Facilities API
export const facilityAPI = {
  getPublic: () =>
    api.get('/public/facilities'),

  getAll: (params?: { search?: string; is_active?: boolean }) =>
    api.get('/facilities', { params }),

  create: (data: { name: string; description?: string; display_order?: number; is_active: boolean }, photos?: File[]) =>
    api.post('/facilities', buildFacilityFormData(data, photos)),

  update: (id: number, data: { name: string; description?: string; display_order?: number; is_active: boolean }, photos?: File[]) => {
    const formData = buildFacilityFormData(data, photos);
    formData.append('_method', 'PUT');
    return api.post(`/facilities/${id}`, formData);
  },

  delete: (id: number) =>
    api.delete(`/facilities/${id}`),

  deletePhoto: (facilityId: number, photoId: number) =>
    api.delete(`/facilities/${facilityId}/photos/${photoId}`),
};

// Landing Page API
export const landingPageAPI = {
  getPublic: () =>
    api.get('/public/landing-page'),

  getAdmin: () =>
    api.get('/landing-page'),

  update: (content: LandingContent, media?: { logo?: File | null; hero_background?: File | null; hero_video?: File | null }) =>
    api.post('/landing-page', buildLandingPageFormData(content, media)),
};

// News API
export const newsAPI = {
  getPublic: (params?: { limit?: number }) =>
    api.get('/public/news', { params }),

  getPublicBySlug: (slug: string) =>
    api.get(`/public/news/${slug}`),

  getAll: (params?: { page?: number; per_page?: number; search?: string; category?: string; status?: 'published' | 'draft' }) =>
    api.get('/news', { params }),

  getById: (id: number) =>
    api.get(`/news/${id}`),

  uploadContentImage: (image: File) => {
    const formData = new FormData();
    formData.append('image', image);
    return api.post('/news/upload-image', formData);
  },

  deleteContentImage: (path: string) =>
    api.post('/news/delete-image', { path }),

  create: (data: NewsPayload, image?: File | null) =>
    api.post('/news', buildNewsFormData(data, image)),

  update: (id: number, data: Partial<NewsPayload>, image?: File | null) => {
    const formData = buildNewsFormData(data, image);
    formData.append('_method', 'PUT');
    return api.post(`/news/${id}`, formData);
  },

  delete: (id: number) =>
    api.delete(`/news/${id}`),
};

// Attendance API
export const attendanceAPI = {
  // Session management (Teacher)
  startSession: (data: {
    class_id: number;
    subject: string;
    duration_minutes?: number;
  }) => api.post('/attendance/session/start', data),
  
  stopSession: (sessionId: number) =>
    api.post(`/attendance/session/${sessionId}/stop`),
  
  getActiveSessions: () =>
    api.get('/attendance/sessions/active'),
  
  getSessionById: (id: number) =>
    api.get(`/attendance/sessions/${id}`),
  
  // QR Scanning (Student)
  scanQR: (data: {
    qr_token: string;
    photo: string; // base64
    ip_address?: string;
  }) => api.post('/attendance/scan', data),
  
  // Get attendance records
  getBySession: (sessionId: number) =>
    api.get(`/attendance/session/${sessionId}/records`),
  
  getStudentAttendance: (studentId: number, params?: { month?: number; year?: number }) =>
    api.get(`/attendance/student/${studentId}`, { params }),
  
  getStudentHistory: () =>
    api.get('/attendance/history'),
  
  getClassAttendance: (classId: number, params?: { date?: string }) =>
    api.get(`/attendance/class/${classId}`, { params }),
};

// Quiz / Ujian Harian API (Mapped to ExamController)
export const quizAPI = {
  getAll: (params?: { status?: string; page?: number }) =>
    api.get('/quizzes', { params: { ...params, type: 'quiz' } }),

  getById: (id: number) =>
    api.get(`/quizzes/${id}`),

  create: (data: {
    title: string;
    subject: string;
    description?: string;
    duration_minutes: number;
    class_ids: number[];
    show_result?: boolean;
    passing_score?: number;
    shuffle_questions?: boolean;
    shuffle_options?: boolean;
  }) => api.post('/quizzes', { ...data, type: 'quiz' }),

  update: (id: number, data: Record<string, unknown>) =>
    api.put(`/quizzes/${id}`, data),

  delete: (id: number) =>
    api.delete(`/quizzes/${id}`),

  publish: (id: number) =>
    api.post(`/quizzes/${id}/publish`),

  unpublish: (id: number) =>
    api.post(`/quizzes/${id}/unpublish`),

  startQuiz: (id: number) =>
    api.post(`/quizzes/${id}/start-quiz`),

  end: (id: number) =>
    api.post(`/quizzes/${id}/end`),

  duplicateFromExam: (quizId: number, data: { source_exam_id: number; replace_existing?: boolean; question_ids?: number[] }) =>
    api.post(`/quizzes/${quizId}/duplicate-from-exam`, data),

  // Questions
  addQuestion: (quizId: number, data: FormData) =>
    api.post(`/quizzes/${quizId}/questions`, data, {
      headers: { 'Content-Type': 'multipart/form-data' },
    }),

  updateQuestion: (questionId: number, data: FormData) => {
    // Use POST with _method spoof for FormData compatibility with Laravel
    data.append('_method', 'PUT');
    return api.post(`/quiz-questions/${questionId}`, data, {
      headers: { 'Content-Type': 'multipart/form-data' },
    });
  },

  deleteQuestion: (questionId: number) =>
    api.delete(`/quiz-questions/${questionId}`),

  // Student actions
  start: (quizId: number) =>
    api.post(`/quizzes/${quizId}/start`),

  syncQuestions: (quizId: number) =>
    api.get(`/quizzes/${quizId}/sync-questions`),

  submitAnswer: (quizId: number, data: { question_id: number; answer: string }) =>
    api.post(`/quizzes/${quizId}/answer`, data),

  submitAnswersBatch: (quizId: number, data: { answers: { question_id: number; answer: string }[] }) =>
    api.post(`/quizzes/${quizId}/answers/batch`, data),

  timeSync: (quizId: number) =>
    api.get(`/quizzes/${quizId}/time-sync`),

  finish: (quizId: number, data?: { answers?: Record<number, string>; time_spent?: number }) =>
    api.post(`/quizzes/${quizId}/finish`, data),

  // Results
  getResults: (quizId: number) =>
    api.get(`/quizzes/${quizId}/results`),

  getStudentResult: (quizId: number, studentId: number) =>
    api.get(`/quizzes/${quizId}/results/${studentId}`),

  gradeAnswer: (quizId: number, answerId: number, data: { score: number; feedback?: string }) =>
    api.post(`/quizzes/${quizId}/grade-answer/${answerId}`, data),
};

// Exam API
export const examAPI = {
  getAll: (params?: { class_id?: number; status?: string; page?: number }) =>
    api.get('/exams', { params }),
  
  getById: (id: number) =>
    api.get(`/exams/${id}`),
  
  create: (data: {
    class_id: number;
    title: string;
    subject: string;
    description?: string;
    start_time: string;
    end_time: string;
    duration: number;
    seb_required?: boolean;
    seb_allow_quit?: boolean;
    seb_quit_password?: string;
    seb_block_screen_capture?: boolean;
    seb_allow_virtual_machine?: boolean;
    seb_show_taskbar?: boolean;
  }) => api.post('/exams', data),
  
  update: (id: number, data: Partial<{
    title: string;
    subject: string;
    description: string;
    start_time: string;
    end_time: string;
    duration: number;
    status: string;
    seb_required: boolean;
    seb_allow_quit: boolean;
    seb_quit_password: string;
    seb_block_screen_capture: boolean;
    seb_allow_virtual_machine: boolean;
    seb_show_taskbar: boolean;
  }>) => api.put(`/exams/${id}`, data),
  
  delete: (id: number) =>
    api.delete(`/exams/${id}`),
  
  // Lock/Unlock (admin only)
  lock: (examId: number) =>
    api.post(`/exams/${examId}/lock`),
  
  unlock: (examId: number) =>
    api.post(`/exams/${examId}/unlock`),
  
  // Questions
  getQuestions: (examId: number) =>
    api.get(`/exams/${examId}/questions`),
  
  addQuestion: (examId: number, data: {
    type: string;
    question_text: string;
    options?: string[];
    correct_answer?: string;
    points: number;
  }) => api.post(`/exams/${examId}/questions`, data),
  
  updateQuestion: (examId: number, questionId: number, data: FormData | Partial<{
    question_text: string;
    options: string[];
    correct_answer: string;
    points: number;
  }>) => {
    if (typeof FormData !== 'undefined' && data instanceof FormData) {
      data.append('_method', 'PUT');
      return api.post(`/questions/${questionId}`, data, {
        headers: { 'Content-Type': 'multipart/form-data' },
      });
    }
    return api.put(`/questions/${questionId}`, data);
  },
  
  deleteQuestion: (examId: number, questionId: number) =>
    api.delete(`/questions/${questionId}`),
  
  // Student exam actions
  start: (examId: number) =>
    api.post(`/exams/${examId}/start`),
  
  submitAnswer: (examId: number, data: {
    question_id: number;
    answer: string;
  }) => api.post(`/exams/${examId}/answer`, data),
  
  submit: (examId: number) =>
    api.post(`/exams/${examId}/finish`),
  
  getResult: (examId: number, studentId?: number) =>
    studentId
      ? api.get(`/exams/${examId}/results/${studentId}`)
      : api.get(`/exams/${examId}/results`),
  
  getAllResults: (examId: number) =>
    api.get(`/exams/${examId}/results`),

  republish: (
    examId: number,
    data: {
      start_time: string;
      duration_minutes: number;
      keep_class_schedules?: boolean;
      class_ids?: number[];
      reason?: string;
    }
  ) => api.post(`/exams/${examId}/republish`, data),
};

// Exam Settings API
export const examSettingsAPI = {
  getResultsVisibility: () =>
    api.get('/exam-results-visibility'),

  updateResultsVisibility: (teacherExamResultsHidden: boolean) =>
    api.put('/exam-results-visibility', {
      teacher_exam_results_hidden: teacherExamResultsHidden,
    }),
};

// Monitoring API
export const monitoringAPI = {
  uploadSnapshot: (data: {
    exam_id: number;
    photo: string; // base64
  }) => {
    // Convert base64 to blob and send as FormData
    const formData = new FormData();
    try {
      const byteString = atob(data.photo.split(',')[1]);
      const mimeString = data.photo.split(',')[0].split(':')[1].split(';')[0] || 'image/jpeg';
      const ab = new ArrayBuffer(byteString.length);
      const ia = new Uint8Array(ab);
      for (let i = 0; i < byteString.length; i++) {
        ia[i] = byteString.charCodeAt(i);
      }
      const blob = new Blob([ab], { type: mimeString });
      // Use File instead of Blob for better MIME detection on backend
      const file = new File([blob], `snapshot_${Date.now()}.jpg`, { type: mimeString });
      formData.append('image', file);
    } catch (e) {
      console.error('[Snapshot] Failed to convert base64 to file:', e);
      return Promise.reject(e);
    }
    
    // DON'T set Content-Type manually — let axios/browser set it with correct boundary
    return api.post(`/exams/${data.exam_id}/snapshot`, formData, {
      timeout: 30000, // 30s timeout for upload
    });
  },
  
  // Upload snapshot directly from a Blob (no base64 conversion needed)
  uploadSnapshotBlob: (examId: number, blob: Blob) => {
    const formData = new FormData();
    const ext = blob.type === 'image/png' ? 'png' : blob.type === 'image/webp' ? 'webp' : 'jpg';
    const file = new File([blob], `snapshot_${Date.now()}.${ext}`, { type: blob.type || 'image/jpeg' });
    formData.append('image', file);
    return api.post(`/exams/${examId}/snapshot`, formData, {
      timeout: 15000, // 15s — snapshots are now small (320×240 JPEG)
    });
  },

  uploadBaselineBlob: (examId: number, blob: Blob) => {
    const formData = new FormData();
    const ext = blob.type === 'image/png' ? 'png' : blob.type === 'image/webp' ? 'webp' : 'jpg';
    const file = new File([blob], `baseline_${Date.now()}.${ext}`, { type: blob.type || 'image/jpeg' });
    formData.append('image', file);
    return api.post(`/exams/${examId}/baseline`, formData, {
      timeout: 20000,
    });
  },

  reportViolation: (data: {
    exam_id: number;
    type: string;
    description?: string;
    screenshot?: Blob;
    metadata?: Record<string, string | number | boolean>;
  }) => {
    // If screenshot is included, send as FormData
    if (data.screenshot) {
      const formData = new FormData();
      formData.append('type', data.type);
      if (data.description) formData.append('description', data.description);
      if (data.metadata) formData.append('metadata', JSON.stringify(data.metadata));
      const file = new File([data.screenshot], `violation_${Date.now()}.jpg`, { type: 'image/jpeg' });
      formData.append('screenshot', file);
      return api.post(`/exams/${data.exam_id}/violation`, formData, { timeout: 15000 });
    }
    return api.post(`/exams/${data.exam_id}/violation`, data);
  },

  heartbeat: (
    examId: number,
    data?: {
      page_visible?: boolean;
      focused?: boolean;
    }
  ) => api.post(`/exams/${examId}/heartbeat`, data ?? {}),
  
  getViolations: (examId: number, studentId?: number) =>
    api.get(`/exams/${examId}/results/${studentId}`),
  
  getExamMonitoring: (examId: number) =>
    api.get(`/exams/${examId}/monitoring`),
};

// Schedule API
export const scheduleAPI = {
  getAll: (params?: { class_id?: number; teacher_id?: number; day?: number }) =>
    api.get('/schedules', { params }),
  
  getById: (id: number) =>
    api.get(`/schedules/${id}`),
  
  create: (data: {
    class_id: number;
    subject: string;
    teacher_id: number;
    day_of_week: number;
    start_time: string;
    end_time: string;
    room?: string;
  }) => api.post('/schedules', data),
  
  update: (id: number, data: Partial<{
    class_id: number;
    subject: string;
    teacher_id: number;
    day_of_week: number;
    start_time: string;
    end_time: string;
    room: string;
  }>) => api.put(`/schedules/${id}`, data),
  
  delete: (id: number) =>
    api.delete(`/schedules/${id}`),
  
  getToday: (classId?: number) =>
    api.get('/schedules/today', { params: { class_id: classId } }),

  getMySchedule: () =>
    api.get('/my-schedule'),

  getTeacherSchedule: () =>
    api.get('/teacher-schedule'),
};

// Dashboard Stats API
export const statsAPI = {
  getAdminStats: () =>
    api.get('/stats/admin'),
  
  getTeacherStats: () =>
    api.get('/stats/teacher'),
  
  getStudentStats: () =>
    api.get('/stats/student'),
  
  getAttendanceChart: (params?: { period?: 'week' | 'month' | 'year' }) =>
    api.get('/stats/attendance-chart', { params }),
  
  getRecentActivities: (limit?: number) =>
    api.get('/stats/activities', { params: { limit } }),
};

// Material/Content API  
export const materialAPI = {
  getAll: (params?: { class_id?: number; subject?: string; page?: number }) =>
    api.get('/materials', { params }),
  
  getById: (id: number) =>
    api.get(`/materials/${id}`),
  
  create: (formData: FormData) =>
    api.post('/materials', formData, {
      headers: { 'Content-Type': 'multipart/form-data' },
      timeout: 300000, // 5 minutes for large video uploads
    }),
  
  update: (id: number, formData: FormData) =>
    api.post(`/materials/${id}`, formData, {
      headers: { 'Content-Type': 'multipart/form-data' },
      timeout: 300000, // 5 minutes for large video uploads
    }),
  
  delete: (id: number) =>
    api.delete(`/materials/${id}`),
  
  download: (id: number) =>
    api.get(`/materials/${id}/download`, {
      responseType: 'blob',
      timeout: 120000, // 2 min for large downloads
    }),
};

// Assignment/Tugas API
export const assignmentAPI = {
  getAll: (params?: { class_id?: number; status?: string }) =>
    api.get('/assignments', { params }),
  
  getById: (id: number) =>
    api.get(`/assignments/${id}`),
  
  create: (formData: FormData) =>
    api.post('/assignments', formData, {
      headers: { 'Content-Type': 'multipart/form-data' },
    }),
  
  update: (id: number, formData: FormData) =>
    api.post(`/assignments/${id}`, formData, {
      headers: { 'Content-Type': 'multipart/form-data' },
    }),
  
  delete: (id: number) =>
    api.delete(`/assignments/${id}`),
  
  // Student submit assignment
  submit: (assignmentId: number, formData: FormData) =>
    api.post(`/assignments/${assignmentId}/submit`, formData, {
      headers: { 'Content-Type': 'multipart/form-data' },
    }),
  
  // Get submissions for an assignment (teacher)
  getSubmissions: (assignmentId: number) =>
    api.get(`/assignments/${assignmentId}/submissions`),
  
  // Grade a submission (teacher)
  grade: (submissionId: number, data: { score: number; feedback?: string }) =>
    api.post(`/submissions/${submissionId}/grade`, data),
  
  // Get new assignments count (student dashboard)
  getNewCount: () =>
    api.get('/assignments-new-count'),
  
  // Get pending assignments (student)
  getPending: () =>
    api.get('/assignments-pending'),

  // Export submissions to Excel (teacher)
  exportSubmissions: (assignmentId: number) =>
    api.get(`/assignments/${assignmentId}/export-submissions`, {
      responseType: 'blob',
    }),
};

// Announcement API
export const announcementAPI = {
  getAll: (params?: { all?: boolean }) =>
    api.get('/announcements', { params }),
  
  getById: (id: number) =>
    api.get(`/announcements/${id}`),
  
  create: (data: {
    title: string;
    content: string;
    priority?: 'normal' | 'important' | 'urgent';
    target?: 'all' | 'guru' | 'siswa';
    published_at?: string;
    expires_at?: string;
  }) =>
    api.post('/announcements', data),
  
  update: (id: number, data: {
    title?: string;
    content?: string;
    priority?: 'normal' | 'important' | 'urgent';
    target?: 'all' | 'guru' | 'siswa';
    is_active?: boolean;
    expires_at?: string;
  }) =>
    api.put(`/announcements/${id}`, data),
  
  delete: (id: number) =>
    api.delete(`/announcements/${id}`),
  
  // Get latest announcements for dashboard
  getLatest: (limit?: number) =>
    api.get('/announcements-latest', { params: { limit } }),
  
  // Get unread count
  getUnreadCount: () =>
    api.get('/announcements-unread-count'),
};

// Summative Score API (Nilai Sumatif)
export const summativeAPI = {
  getSubjects: (class_id: number) =>
    api.get('/summative-scores/subjects', { params: { class_id } }),

  getScores: (params: {
    class_id: number;
    subject: string;
    academic_year: string;
    semester: 'ganjil' | 'genap';
  }) => api.get('/summative-scores', { params }),

  bulkUpsert: (data: {
    class_id: number;
    subject: string;
    academic_year: string;
    semester: 'ganjil' | 'genap';
    scores: Array<{
      student_id: number;
      sumatif_items: Array<number | null>;
      nilai_tes?: number | null;
      nilai_non_tes?: number | null;
    }>;
  }) => api.post('/summative-scores/bulk', data),

  lock: (data: {
    class_id: number;
    subject: string;
    academic_year: string;
    semester: 'ganjil' | 'genap';
  }) => api.post('/summative-scores/lock', data),

  unlock: (data: {
    class_id: number;
    subject: string;
    academic_year: string;
    semester: 'ganjil' | 'genap';
  }) => api.post('/summative-scores/unlock', data),
};

// Bank Question API
export const bankQuestionAPI = {
  // For teachers
  getAll: (params?: { subject?: string; grade_level?: string; difficulty?: string; search?: string }) =>
    api.get('/bank-questions', { params }),
  
  create: (data: {
    subject: string;
    type: 'pilihan_ganda' | 'essay';
    question: string;
    options?: string[];
    correct_answer: string;
    explanation?: string;
    difficulty: 'mudah' | 'sedang' | 'sulit';
    grade_level: '10' | '11' | '12' | 'semua';
    class_id?: number;
  }) =>
    api.post('/bank-questions', data),
  
  update: (id: number, data: {
    subject?: string;
    type?: 'pilihan_ganda' | 'essay';
    question?: string;
    options?: string[];
    correct_answer?: string;
    explanation?: string;
    difficulty?: 'mudah' | 'sedang' | 'sulit';
    grade_level?: '10' | '11' | '12' | 'semua';
    class_id?: number;
    is_active?: boolean;
  }) =>
    api.put(`/bank-questions/${id}`, data),
  
  delete: (id: number) =>
    api.delete(`/bank-questions/${id}`),
  
  bulkCreate: (questions: Array<{
    subject: string;
    type: 'pilihan_ganda' | 'essay';
    question: string;
    options?: string[];
    correct_answer: string;
    explanation?: string;
    difficulty: 'mudah' | 'sedang' | 'sulit';
    grade_level: '10' | '11' | '12' | 'semua';
    class_id?: number;
  }>) =>
    api.post('/bank-questions/bulk', { questions }),
  
  duplicate: (id: number) =>
    api.post(`/bank-questions/${id}/duplicate`),
  
  // For students
  getSubjects: (gradeLevel?: string) =>
    api.get('/bank-questions/subjects', { params: { grade_level: gradeLevel } }),
  
  getPracticeQuestions: (params: { subject: string; grade_level?: string; difficulty?: string; limit?: number }) =>
    api.get('/bank-questions/practice', { params }),

  savePracticeResult: (data: {
    subject: string;
    grade_level: string;
    mode: 'tryout' | 'belajar';
    total_questions: number;
    correct_answers: number;
    score: number;
    time_spent: number;
  }) =>
    api.post('/bank-questions/practice-result', data),

  getPracticeStats: () =>
    api.get('/bank-questions/practice-stats'),
};

// PDF Import API
export const pdfImportAPI = {
  // Get available formats
  getFormats: () =>
    api.get('/pdf-import/formats'),
  
  // Parse PDF file (upload)
  parsePdf: (file: File, format?: string, answerKeyFile?: File) => {
    const formData = new FormData();
    formData.append('pdf_file', file);
    if (format) formData.append('format', format);
    if (answerKeyFile) formData.append('answer_key_file', answerKeyFile);
    
    return api.post('/pdf-import/parse', formData, {
      headers: { 'Content-Type': 'multipart/form-data' },
    });
  },
  
  // Parse PDF from URL
  parseFromUrl: (url: string, format?: string) =>
    api.post('/pdf-import/parse-url', { url, format }),
  
  // Import parsed questions to database
  importQuestions: (data: {
    questions: Array<{
      number: number;
      question: string;
      options: string[];
      correct_answer: string;
      explanation?: string;
      difficulty?: string;
    }>;
    subject: string;
    grade_level: '10' | '11' | '12' | 'semua';
    difficulty?: string;
    source?: string;
  }) =>
    api.post('/pdf-import/import', data),
};

// URL Import API (utbk.or.id)
export const urlImportAPI = {
  // Preview questions from URL
  preview: (url: string) =>
    api.post('/url-import/preview', { url }),
  
  // Import questions from URL
  import: (data: {
    url: string;
    subject: string;
    difficulty?: 'mudah' | 'sedang' | 'sulit';
    grade_level?: '10' | '11' | '12' | 'semua';
    class_id?: number;
    selected_questions?: number[];
  }) =>
    api.post('/url-import/import', data),
};

// Notification API
export const notificationAPI = {
  getAll: (params?: { page?: number; per_page?: number; unread_only?: boolean }) =>
    api.get('/notifications', { params }),

  getUnreadCount: () =>
    api.get('/notifications/unread-count'),

  markAsRead: (id: number) =>
    api.post(`/notifications/${id}/read`),

  markAllAsRead: () =>
    api.post('/notifications/read-all'),

  delete: (id: number) =>
    api.delete(`/notifications/${id}`),
};

// Progress Report API
export const progressAPI = {
  getStudentReport: (studentId: number, params?: { semester?: string; academic_year?: string }) =>
    api.get(`/progress/student/${studentId}`, { params }),

  getClassReport: (classId: number, params?: { semester?: string; academic_year?: string }) =>
    api.get(`/progress/class/${classId}`, { params }),

  getSemesters: () =>
    api.get('/progress/semesters'),
};

// Export API 
export const exportAPI = {
  exportGrades: (params: { class_id?: number; exam_id?: number; format: 'xlsx' | 'pdf' }) =>
    api.get('/export/grades', { params, responseType: 'blob', timeout: 120000 }),

  exportAttendance: (params: {
    class_id?: number;
    period?: 'week' | 'month' | 'semester';
    week?: number;
    month?: number;
    year?: number;
    semester?: number;
    academic_year?: string;
    format: 'xlsx' | 'pdf';
  }) =>
    api.get('/export/attendance', { params, responseType: 'blob', timeout: 120000 }),

  exportStudentReport: (studentId: number, params: { semester?: string; format: 'xlsx' | 'pdf' }) =>
    api.get(`/export/student/${studentId}`, { params, responseType: 'blob', timeout: 120000 }),

  exportExamResults: (examId: number, params: { format: 'xlsx' | 'pdf'; class_id?: number }) =>
    api.get(`/export/exam-results/${examId}`, { params, responseType: 'blob', timeout: 120000 }),

  exportQuizResults: (quizId: number, params: { format: 'xlsx' | 'pdf' }) =>
    api.get(`/export/quiz-results/${quizId}`, { params, responseType: 'blob', timeout: 120000 }),
};

// Audit Log API
export const auditLogAPI = {
  getAll: (params?: { page?: number; per_page?: number; user_id?: number; action?: string; date_from?: string; date_to?: string }) =>
    api.get('/audit-logs', { params }),

  getActions: () =>
    api.get('/audit-logs/actions'),
};

// Graduation API
export const graduationAPI = {
  // Student - check if NIS is required for verification
  checkRequirements: () =>
    api.get('/graduation/check-requirements'),

  // Student - get my graduation status (requires NISN + optional NIS verification)
  getMyGraduation: (data: { nisn: string; nis?: string }) =>
    api.post('/graduation/my-status', data),

  // Admin - get graduations by class (includes pickup_message)
  getByClass: (classId: number) =>
    api.get(`/graduations/class/${classId}`),

  // Admin - set graduation status for single student (includes 'pending' to reset)
  setGraduationStatus: (studentId: number, classId: number, data: { status: 'lulus' | 'tidak_lulus' | 'pending'; notes?: string }) =>
    api.post(`/graduations/${studentId}/${classId}`, data),

  // Admin - bulk set graduation status
  bulkSetGraduationStatus: (data: {
    class_id: number;
    student_ids: number[];
    status: 'lulus' | 'tidak_lulus' | 'pending';
    notes?: string;
  }) =>
    api.post('/graduations/bulk', data),

  // Admin - update pickup message for a class
  updatePickupMessage: (classId: number, pickup_message: string | null) =>
    api.post(`/graduations/class/${classId}/pickup-message`, { pickup_message }),

  // Admin - announcement settings (countdown)
  getAnnouncementSettings: () =>
    api.get('/graduations/announcement-settings'),
  updateAnnouncementSettings: (data: { active: boolean; datetime: string | null }) =>
    api.post('/graduations/announcement-settings', data),

  // Public (no auth required)
  publicGetSettings: () =>
    api.get('/public/graduation/settings'),
  publicCheck: (data: { nisn: string; nis?: string }) =>
    api.post('/public/graduation/check', data),
};

// ─── Absen Masuk — Staff & Guru ──────────────────────────────────────────────
export const staffAttendanceAPI = {
  /** Guru/staff: absen via scan barcode */
  barcodeCheckIn: (data: {
    barcode_token: string;
    device_id?: string;
    latitude?: number;
    longitude?: number;
  }) =>
    api.post<{
      success: boolean;
      message: string;
      data?: { checked_in_at: string; location_method: string };
    }>('/staff-attendance/barcode/check-in', data),

  /** Guru/staff: tap absen masuk via GPS (legacy, masih tersedia) */
  checkIn: (data: {
    latitude?: number;
    longitude?: number;
    device_id?: string;
    notes?: string;
  }) => api.post<{
    success: boolean;
    message: string;
    data?: {
      checked_in_at: string;
      location_method: 'gps' | 'manual';
      is_location_valid: boolean;
      distance_meters: number | null;
    };
  }>('/staff-attendance/check-in', data),

  /** Cek apakah sudah absen hari ini */
  todayStatus: () => api.get<{
    success: boolean;
    data: {
      has_checked_in: boolean;
      checked_in_at: string | null;
      location_method: 'gps' | 'manual' | 'barcode' | null;
      is_location_valid: boolean;
      distance_meters: number | null;
      has_checked_out: boolean;
      checked_out_at: string | null;
      check_out_distance_meters: number | null;
    };
  }>('/staff-attendance/today'),

  /** Riwayat 30 hari terakhir */
  myHistory: () => api.get('/staff-attendance/history'),

  /** Admin: rekap harian */
  adminIndex: (params?: { date?: string; role?: 'guru' | 'staff' }) =>
    api.get('/staff-attendance', { params }),

  /** Admin: download CSV */
  adminExportCsv: (params?: { date?: string; role?: 'guru' | 'staff' }) =>
    api.get('/staff-attendance/export', { params, responseType: 'blob' as const }),

  /** Admin: baca pengaturan */
  getSettings: () => api.get<{
    success: boolean;
    data: {
      school_latitude: number | null;
      school_longitude: number | null;
      radius_meters: number;
      check_in_start: string;
      check_in_end: string;
      check_out_start: string;
      check_out_end: string;
    };
  }>('/staff-attendance/settings'),

  /** Admin: simpan pengaturan */
  updateSettings: (data: {
    school_latitude?: number | null;
    school_longitude?: number | null;
    radius_meters?: number;
    check_in_start?: string;
    check_in_end?: string;
    check_out_start?: string;
    check_out_end?: string;
  }) => api.post('/staff-attendance/settings', data),

  /** Admin: ambil token barcode aktif (auto-generate jika belum ada) */
  getBarcodeToken: () =>
    api.get<{ success: boolean; data: { barcode_token: string } }>('/staff-attendance/barcode'),

  /** Admin: generate barcode baru (token lama langsung invalid) */
  regenerateBarcode: () =>
    api.post<{ success: boolean; message: string; data: { barcode_token: string } }>(
      '/staff-attendance/barcode/regenerate'
    ),

  /** Guru/staff: absen pulang via GPS */
  checkOut: (data: { latitude: number; longitude: number; device_id?: string }) =>
    api.post<{
      success: boolean;
      message: string;
      data?: { checked_out_at: string; distance_meters: number | null };
    }>('/staff-attendance/check-out', data),
};
