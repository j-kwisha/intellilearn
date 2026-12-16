import { useEffect, useState } from 'react';
import api from '../../services/api';
import ProgressLineChart from '../../components/analytics/ProgressLineChart';

const display = (value, suffix = '') => value == null ? 'No data' : `${Math.round(Number(value))}${suffix}`;

export default function InstructorAnalyticsPage() {
  const [courses, setCourses] = useState([]);
  const [courseId, setCourseId] = useState('');
  const [analytics, setAnalytics] = useState(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState('');

  useEffect(() => {
    api.get('/courses').then(({ data }) => {
      const items = data.courses || [];
      setCourses(items);
      setCourseId(items[0]?.id ? String(items[0].id) : '');
    }).catch(() => setError('Could not load your courses.')).finally(() => setLoading(false));
  }, []);

  useEffect(() => {
    if (!courseId) return;
    api.get(`/learning-analytics/courses/${courseId}`)
      .then(({ data }) => setAnalytics(data))
      .catch((err) => setError(err.response?.data?.message || 'Could not load course analytics.'))
      .finally(() => setLoading(false));
  }, [courseId]);

  if (!courses.length && !loading) return <div className="learning-empty"><h2>Learning Analytics</h2><p>Create a course to begin monitoring student progress.</p></div>;

  return (
    <div className="learning-page learning-page--instructor">
      <section className="learning-hero">
        <div><p className="learning-eyebrow">COURSE MONITORING</p><h1>Student Learning Analytics</h1><p>Review actual module completion, assessment performance, and login activity. No predictive risk label is assigned.</p></div>
        <label className="learning-course-select">Course<select value={courseId} onChange={(event) => { setLoading(true); setError(''); setAnalytics(null); setCourseId(event.target.value); }}>{courses.map((course) => <option key={course.id} value={course.id}>{course.code} — {course.name}</option>)}</select></label>
      </section>

      {loading ? <div className="learning-loading"><span /></div> : error ? <div className="learning-alert">{error}</div> : analytics && <>
        <section className="learning-metrics" aria-label="Class progress summary">
          <Metric label="Enrolled students" value={analytics.summary.total_students} detail="Active enrollment" />
          <Metric label="Module completion" value={display(analytics.summary.average_module_completion, '%')} detail="Class average" />
          <Metric label="Assessment performance" value={display(analytics.summary.average_assessment_performance, '%')} detail="Graded results" />
          <Metric label="Recently active" value={`${analytics.summary.active_students_14d} / ${analytics.summary.total_students}`} detail="Logged in within 14 days" />
        </section>

        <section className="learning-panel">
          <div className="learning-panel-heading"><div><h2>Class progress by module</h2><p>The green line shows class completion; the blue line shows average graded performance.</p></div></div>
          <ProgressLineChart data={analytics.trend} completionLabel="Class completion" assessmentLabel="Class assessment average" />
        </section>

        <section className="learning-panel">
          <div className="learning-panel-heading"><div><h2>Student progress</h2><p>Use recorded evidence to decide who needs feedback or a follow-up.</p></div></div>
          <div className="learning-table-wrap"><table className="learning-table"><thead><tr><th>Student</th><th>Modules</th><th>Completion</th><th>Assessment average</th><th>Logins (14 days)</th><th>Last login</th></tr></thead><tbody>
            {analytics.students.map((student) => <tr key={student.id}><td><strong>{student.name}</strong><span>{student.email}</span></td><td>{student.modules_done} / {student.modules_total}</td><td><div className="learning-progress-cell"><i><b style={{ width: `${student.progress_percent}%` }} /></i>{display(student.progress_percent, '%')}</div></td><td>{display(student.assessment_average, '%')}</td><td>{student.login_count_14d}</td><td>{student.last_login_at ? new Date(student.last_login_at).toLocaleDateString() : 'No activity'}</td></tr>)}
            {!analytics.students.length && <tr><td colSpan="6" className="learning-table-empty">No actively enrolled students yet.</td></tr>}
          </tbody></table></div>
        </section>
      </>}
    </div>
  );
}

function Metric({ label, value, detail }) {
  return <article className="learning-metric"><p>{label}</p><strong>{value}</strong><span>{detail}</span></article>;
}
