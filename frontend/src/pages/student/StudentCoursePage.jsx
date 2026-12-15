import { useState, useEffect } from 'react';
import { useParams, Link, useSearchParams } from 'react-router-dom';
import api from '../../services/api';
import AssessmentSchedule from '../../components/AssessmentSchedule';
import PushPinIcon from '@mui/icons-material/PushPin';

function LessonAssessmentLink({ assessment, courseId }) {
  return (
    <Link
      to={`/student/courses/${courseId}/assessments/${assessment.id}`}
      className="student-lesson-assessment"
    >
      <span className="student-lesson-assessment-icon" aria-hidden="true">
        <svg viewBox="0 0 24 24" fill="none"><path d="M7 3h8l4 4v14H7V3Z" stroke="currentColor" strokeWidth="1.8" strokeLinejoin="round"/><path d="M9 12l2 2 4-4" stroke="currentColor" strokeWidth="1.8" strokeLinecap="round" strokeLinejoin="round"/></svg>
      </span>
      <span className="student-lesson-assessment-main">
        <strong>{assessment.title}</strong>
        <span className="student-lesson-assessment-meta">
          <span className="student-lesson-assessment-type">{assessment.type.replace(/_/g, ' ')}</span>
          <span>{assessment.type === 'individual_activity' && assessment.file_path ? 'File assignment' : `${assessment.questions_count || 0} questions · ${Math.round(Number(assessment.total_points || 0))} pts`}</span>
          {assessment.time_limit_minutes && <span>⏱ {assessment.time_limit_minutes} min</span>}
        </span>
        <AssessmentSchedule assessment={assessment} />
      </span>
      {assessment.my_best_score !== null && assessment.my_best_score !== undefined ? (
        <span className={`student-lesson-assessment-score ${assessment.my_best_score >= 75 ? 'student-lesson-assessment-score--pass' : 'student-lesson-assessment-score--fail'}`}>
          {Math.round(Number(assessment.my_best_score))}%
        </span>
      ) : assessment.my_attempts > 0 ? (
        <span className="student-lesson-assessment-pending">
          {assessment.my_grading_status === 'grading_error' ? 'Grading Error' : 'Pending Grade'}
        </span>
      ) : (
        <span className="student-lesson-assessment-open">Open →</span>
      )}
    </Link>
  );
}

export default function StudentCoursePage() {
  const { courseId } = useParams();
  const [course, setCourse] = useState(null);
  const [lessons, setLessons] = useState([]);
  const [assessments, setAssessments] = useState([]);
  const [announcements, setAnnouncements] = useState([]);
  const [searchParams, setSearchParams] = useSearchParams();
  const requestedTab = searchParams.get('tab');
  const tab = ['syllabus', 'lessons', 'announcements'].includes(requestedTab)
    ? requestedTab
    : (requestedTab === 'assessments' ? 'lessons' : 'syllabus');
  const setTab = value => setSearchParams(previous => {
    const next = new URLSearchParams(previous);
    next.set('tab', value);
    return next;
  }, { replace: true });
  const [loading, setLoading] = useState(true);
  const [updatingLessonId, setUpdatingLessonId] = useState(null);
  const [progressError, setProgressError] = useState('');

  useEffect(() => {
    Promise.all([
      api.get(`/courses/${courseId}`),
      api.get(`/courses/${courseId}/lessons`),
      api.get(`/courses/${courseId}/assessments`),
      api.get(`/courses/${courseId}/announcements`),
    ])
      .then(([courseRes, lessonsRes, assessmentsRes, annRes]) => {
        setCourse(courseRes.data.course);
        setLessons(lessonsRes.data.lessons);
        setAssessments(assessmentsRes.data.assessments);
        setAnnouncements(annRes.data.announcements);
      })
      .catch(console.error)
      .finally(() => setLoading(false));
  }, [courseId]);

  const markLessonDone = async (lessonId) => {
    setUpdatingLessonId(lessonId);
    setProgressError('');
    try {
      const response = await api.put(`/courses/${courseId}/lessons/${lessonId}/progress`, {
        status: 'done',
        time_spent_seconds: 0,
      });
      const status = response.data?.progress?.status || 'done';
      setLessons((current) => current.map((lesson) => (
        lesson.id === lessonId ? { ...lesson, my_progress: status } : lesson
      )));
    } catch (error) {
      console.error(error);
      setProgressError(error.response?.data?.message || 'Could not mark the lesson as done. Please try again.');
    } finally {
      setUpdatingLessonId(null);
    }
  };

  if (loading) {
    return <div className="flex items-center justify-center h-64">
      <div className="animate-spin rounded-full h-8 w-8 border-b-2 border-indigo-600"></div>
    </div>;
  }

  if (!course) return <p className="text-slate-500">Course not found.</p>;

  const statusClass = (status) => `lesson-progress-badge lesson-progress-badge--${(status || 'pending').replace('_', '-')}`;
  const statusLabel = (status) => (status || 'pending').replace('_', ' ');
  const assessmentsForLesson = (lessonId) => assessments.filter((assessment) => (
    Number(assessment.lesson_id || assessment.lesson?.id) === Number(lessonId)
  ));
  const unassignedAssessments = assessments.filter((assessment) => !assessment.lesson_id && !assessment.lesson?.id);

  return (
    <div className="space-y-6">
      {/* Course header */}
      <div className="bg-white rounded-xl border border-slate-200 p-6">
        <h2 className="text-xl font-bold text-slate-800">{course.name}</h2>
        <p className="text-sm text-slate-500 mt-1">{[course.code, course.year_level, course.section, course.semester].filter(Boolean).join(' · ')}</p>
        {course.description && <p className="text-sm text-slate-600 mt-3">{course.description}</p>}
      </div>

      {/* Tabs */}
      <div className="std-course-tab-bar">
        {['syllabus', 'lessons', 'announcements'].map((t) => (
          <button
            key={t}
            onClick={() => setTab(t)}
            className={`std-course-tab-btn ${tab === t ? 'std-course-tab-btn--active' : ''}`}
          >
            {t.charAt(0).toUpperCase() + t.slice(1)}
          </button>
        ))}
      </div>

      {tab === 'syllabus' && (
        <div className="bg-white rounded-xl border border-slate-200 p-6 space-y-5">
          <div><h3 className="font-bold text-slate-800">Course Syllabus</h3><p className="text-xs text-slate-500 mt-1">Course information provided by your instructor.</p></div>
          <SyllabusSection title="Course description" text={course.description} />
          <SyllabusSection title="Syllabus details" text={course.syllabus_details} />
          <SyllabusSection title="Instructor consultation time" text={course.consultation_hours} />
          <SyllabusSection title="Instructor" text={course.instructor ? `${course.instructor.first_name} ${course.instructor.last_name} · ${course.instructor.email}` : ''} />
        </div>
      )}

      {/* Lessons tab */}
      {tab === 'lessons' && (
        <div className="space-y-3">
          {progressError && (
            <p role="alert" className="lesson-progress-error">{progressError}</p>
          )}
          {lessons.length === 0 ? (
            <p className="text-slate-500 bg-white rounded-xl border border-slate-200 p-6 text-center">
              No lessons available yet.
            </p>
          ) : (
            lessons.map((lesson) => (
              <div
                key={lesson.id}
                className="bg-white rounded-xl border border-slate-200 p-5 hover:border-indigo-300 hover:shadow-sm transition-all duration-150"
              >
                <div className="flex items-center justify-between gap-4">
                  <Link
                    to={`/student/courses/${courseId}/lessons/${lesson.id}`}
                    className="min-w-0 flex-1 rounded-lg focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-4 focus-visible:outline-indigo-500"
                  >
                    <div>
                      <h4 className="font-semibold text-slate-800">
                        Lesson {lesson.order + 1}: {lesson.title}
                      </h4>
                      {lesson.topic && (
                        <span className="inline-block mt-1.5 text-xs bg-indigo-50 text-indigo-600 px-2 py-0.5 rounded-full">
                          {lesson.topic}
                        </span>
                      )}
                    </div>
                  </Link>
                  <div className="lesson-progress-actions">
                    <span className={statusClass(lesson.my_progress)}>
                      {statusLabel(lesson.my_progress)}
                    </span>
                    {lesson.my_progress !== 'done' && (
                      <button
                        type="button"
                        onClick={() => markLessonDone(lesson.id)}
                        disabled={updatingLessonId === lesson.id}
                        className="lesson-mark-done-btn"
                      >
                        {updatingLessonId === lesson.id ? 'Saving...' : 'Mark as Done'}
                      </button>
                    )}
                  </div>
                </div>
                <div className="student-lesson-assessments">
                  <div className="student-lesson-section-heading">
                    <span>Assessments</span>
                    <span>{assessmentsForLesson(lesson.id).length}</span>
                  </div>
                  {assessmentsForLesson(lesson.id).length === 0 ? (
                    <p className="student-lesson-empty">No assessment has been added to this lesson.</p>
                  ) : assessmentsForLesson(lesson.id).map((assessment) => (
                    <LessonAssessmentLink key={assessment.id} assessment={assessment} courseId={courseId} />
                  ))}
                </div>
              </div>
            ))
          )}
          {unassignedAssessments.length > 0 && (
            <div className="bg-white rounded-xl border border-slate-200 p-5">
              <div className="student-lesson-section-heading">
                <span>Other assessments</span>
                <span>{unassignedAssessments.length}</span>
              </div>
              {unassignedAssessments.map((assessment) => (
                <LessonAssessmentLink key={assessment.id} assessment={assessment} courseId={courseId} />
              ))}
            </div>
          )}
        </div>
      )}

      {/* Announcements tab */}
      {tab === 'announcements' && (
        <div className="space-y-3">
          {announcements.length === 0 ? (
            <p className="text-slate-500 bg-white rounded-xl border border-slate-200 p-6 text-center">
              No announcements yet.
            </p>
          ) : (
            announcements.map((ann) => (
              <div key={ann.id} className="bg-white rounded-xl border border-slate-200 p-5">
                <div className="flex items-start gap-3">
                  {ann.is_pinned && (
                    <PushPinIcon sx={{ fontSize: 16, color: '#f59e0b', marginTop: '3px', flexShrink: 0 }} />
                  )}
                  <div className="flex-1 min-w-0">
                    <h4 className="font-semibold text-slate-800 text-sm">{ann.title}</h4>
                    <p className="text-sm text-slate-600 mt-2 leading-relaxed">{ann.content}</p>
                    <p className="text-xs text-slate-400 mt-2">
                      Posted by {ann.author?.first_name} {ann.author?.last_name} ·{' '}
                      {new Date(ann.created_at).toLocaleDateString('en-PH', { month: 'short', day: 'numeric', year: 'numeric' })}
                    </p>
                  </div>
                </div>
              </div>
            ))
          )}
        </div>
      )}
    </div>
  );
}

function SyllabusSection({ title, text }) {
  return <section><h4 className="text-sm font-semibold text-slate-700">{title}</h4><p className={`text-sm mt-1 whitespace-pre-wrap leading-relaxed ${text ? 'text-slate-600' : 'text-slate-400'}`}>{text || 'Not added yet.'}</p></section>;
}
