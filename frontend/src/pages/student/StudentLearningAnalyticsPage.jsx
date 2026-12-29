import { useEffect, useState } from 'react';
import { Link } from 'react-router-dom';
import api from '../../services/api';
import ProgressLineChart from '../../components/analytics/ProgressLineChart';

const value = (number, suffix = '') => number == null ? 'No data' : `${Math.round(Number(number))}${suffix}`;

export default function StudentLearningAnalyticsPage() {
  const [courses, setCourses] = useState([]);
  const [courseId, setCourseId] = useState('');
  const [plan, setPlan] = useState(null);
  const [loading, setLoading] = useState(true);
  const [planLoading, setPlanLoading] = useState(false);
  const [error, setError] = useState('');

  useEffect(() => {
    api.get('/learning-analytics/student')
      .then(({ data }) => {
        const items = data.courses || [];
        setCourses(items);
        setCourseId(items[0]?.course?.id ? String(items[0].course.id) : '');
      })
      .catch((err) => setError(err.response?.data?.message || 'Could not load learning analytics.'))
      .finally(() => setLoading(false));
  }, []);

  useEffect(() => {
    if (!courseId) return;
    api.get(`/learning-analytics/courses/${courseId}/recommendations`)
      .then(({ data }) => setPlan(data))
      .catch(() => setPlan(null))
      .finally(() => setPlanLoading(false));
  }, [courseId]);

  const current = courses.find((item) => String(item.course.id) === String(courseId));
  if (loading) return <div className="learning-loading"><span /></div>;
  if (error) return <div className="learning-alert">{error}</div>;
  if (!current) return <div className="learning-empty"><h2>Learning Analytics</h2><p>Join a course to begin tracking your progress.</p></div>;

  return (
    <div className="learning-page">
      <section className="learning-hero">
        <div><p className="learning-eyebrow">YOUR LEARNING DATA</p><h1>Learning Analytics</h1><p>Monitor module completion, assessment performance, and recent activity without predictive risk labels.</p></div>
        <label className="learning-course-select">Course<select value={courseId} onChange={(event) => { setPlanLoading(true); setPlan(null); setCourseId(event.target.value); }}>{courses.map((item) => <option key={item.course.id} value={item.course.id}>{item.course.code} — {item.course.name}</option>)}</select></label>
      </section>

      <section className="learning-metrics" aria-label="Course progress summary">
        <Metric label="Modules completed" value={`${current.summary.modules_done} / ${current.summary.modules_total}`} detail={value(current.summary.progress_percent, '% complete')} />
        <Metric label="Assessment average" value={value(current.summary.assessment_average, '%')} detail={`${current.summary.assessments_completed} of ${current.summary.assessments_total} completed`} />
        <Metric label="Recent logins" value={current.summary.login_count_14d} detail="Last 14 days" />
        <Metric label="Last login" value={current.summary.last_login_at ? new Date(current.summary.last_login_at).toLocaleDateString() : 'No activity'} detail="Recorded from this point forward" />
      </section>

      <section className="learning-panel">
        <div className="learning-panel-heading"><div><h2>Progress by module</h2><p>Completion and graded assessment results are shown as separate lines.</p></div></div>
        <ProgressLineChart data={current.trend} />
      </section>

      <div className="learning-two-column">
        <section className="learning-panel">
          <div className="learning-panel-heading"><div><h2>Module details</h2><p>Use each row to see what to continue next.</p></div></div>
          <div className="learning-module-list">{current.modules.map((module) => (
            <article key={module.id} className="learning-module-row">
              <div className={`learning-status learning-status--${module.status}`}>{module.status.replace('_', ' ')}</div>
              <div><h3>{module.title}</h3><p>{module.assessments_completed} of {module.assessment_count} assessments completed</p></div>
              <div className="learning-module-score">{value(module.assessment_average, '%')}<span>assessment</span></div>
              <Link to={`/student/courses/${current.course.id}/lessons/${module.id}`}>Open module</Link>
            </article>
          ))}</div>
        </section>

        <section className="learning-panel learning-plan">
          <div className="learning-panel-heading"><div><p className="learning-eyebrow">AI PERFORMANCE SUPPORT</p><h2>Personal improvement plan</h2><p>Generated from your recorded learning data and module content.</p></div></div>
          {planLoading ? <div className="learning-plan-loading">Preparing your plan…</div> : plan ? <>
            <p className="learning-plan-summary">{plan.summary}</p>
            {plan.recommendations.map((item, index) => <article className="learning-recommendation" key={`${item.title}-${index}`}><span>{index + 1}</span><div><h3>{item.title}</h3><p>{item.reason}</p><strong>{item.action}</strong>{item.lesson_id && <Link to={`/student/courses/${current.course.id}/lessons/${item.lesson_id}`}>Review module →</Link>}</div></article>)}
            <small>{plan.source === 'ai' ? 'AI-generated and grounded in your course data.' : 'Data-based guidance is shown while the AI provider is unavailable.'}</small>
          </> : <p className="learning-muted">Your data is visible above. The recommendation service is temporarily unavailable.</p>}
        </section>
      </div>
    </div>
  );
}

function Metric({ label, value: metricValue, detail }) {
  return <article className="learning-metric"><p>{label}</p><strong>{metricValue}</strong><span>{detail}</span></article>;
}
