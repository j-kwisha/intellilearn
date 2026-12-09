import { useState, useEffect } from 'react';
import { Link } from 'react-router-dom';
import api from '../../services/api';
import ComputerIcon from '@mui/icons-material/Computer';
import SmartToyIcon from '@mui/icons-material/SmartToy';
import EngineeringIcon from '@mui/icons-material/Engineering';
import AutoStoriesIcon from '@mui/icons-material/AutoStories';
import ScienceIcon from '@mui/icons-material/Science';
import LogoutIcon from '@mui/icons-material/Logout';
import MoreVertIcon from '@mui/icons-material/MoreVert';

const courseColors = [
  { bg: '#EEF3FF', icon: <ComputerIcon fontSize="medium" sx={{ color: '#4c6ef5' }} /> },
  { bg: '#FFF0F9', icon: <SmartToyIcon fontSize="medium" sx={{ color: '#C026D3' }} /> },
  { bg: '#FFF7ED', icon: <EngineeringIcon fontSize="medium" sx={{ color: '#EA580C' }} /> },
  { bg: '#F0FDF4', icon: <AutoStoriesIcon fontSize="medium" sx={{ color: '#16A34A' }} /> },
  { bg: '#EFF6FF', icon: <ScienceIcon fontSize="medium" sx={{ color: '#2563EB' }} /> },
];

function JoinByCodeModal({ onClose, onJoined }) {
  const [code, setCode] = useState('');
  const [loading, setLoading] = useState(false);
  const [error, setError] = useState('');

  const handleSubmit = async (e) => {
    e.preventDefault();
    setLoading(true);
    setError('');
    try {
      const res = await api.post('/courses/join', { code: code.trim() });
      onJoined(res.data.message);
    } catch (err) {
      setError(err.response?.data?.message || 'Invalid code. Please try again.');
    } finally {
      setLoading(false);
    }
  };

  return (
    <div className="fixed inset-0 bg-black/40 flex items-center justify-center z-50 p-4">
      <div className="bg-white rounded-2xl shadow-xl w-full max-w-sm p-6">
        <h3 className="text-lg font-bold text-slate-800 mb-1">Join a Course</h3>
        <p className="text-sm text-slate-500 mb-5">Enter the join code provided by your instructor.</p>

        {error && (
          <div className="mb-4 p-3 bg-red-50 border border-red-200 rounded-lg text-sm text-red-600">
            {error}
          </div>
        )}

        <form onSubmit={handleSubmit} className="space-y-4">
          <input
            type="text"
            value={code}
            onChange={(e) => setCode(e.target.value.toUpperCase())}
            placeholder="e.g. AB12CD34"
            maxLength={10}
            required
            autoFocus
            className="w-full px-4 py-3 rounded-lg border border-slate-300 text-center font-mono text-xl tracking-widest font-bold focus:outline-none focus:ring-2 focus:ring-indigo-500 focus:border-transparent uppercase"
          />
          <div className="flex gap-3">
            <button
              type="submit"
              disabled={loading || !code.trim()}
              className="flex-1 bg-indigo-600 text-white py-2.5 rounded-lg text-sm font-medium hover:bg-indigo-700 disabled:opacity-50 transition-colors"
            >
              {loading ? 'Joining...' : 'Join Course'}
            </button>
            <button
              type="button"
              onClick={onClose}
              className="flex-1 bg-white text-slate-700 py-2.5 rounded-lg text-sm font-medium hover:bg-slate-100 border border-slate-300 transition-colors"
            >
              Cancel
            </button>
          </div>
        </form>
      </div>
    </div>
  );
}

function UnenrollModal({ course, loading, error, onCancel, onConfirm }) {
  return (
    <div className="student-course-modal-backdrop" role="presentation" onMouseDown={loading ? undefined : onCancel}>
      <div
        className="student-course-modal"
        role="dialog"
        aria-modal="true"
        aria-labelledby="unenroll-course-title"
        onMouseDown={(event) => event.stopPropagation()}
      >
        <div className="student-course-modal-icon" aria-hidden="true"><LogoutIcon /></div>
        <h3 id="unenroll-course-title">Unenroll from this course?</h3>
        <p>
          <strong>{course.name}</strong> will be removed from your course list. Your existing
          submissions and grades will remain saved.
        </p>
        {error && <div className="student-course-modal-error" role="alert">{error}</div>}
        <div className="student-course-modal-actions">
          <button type="button" className="student-course-modal-cancel" onClick={onCancel} disabled={loading}>
            Keep Course
          </button>
          <button type="button" className="student-course-modal-confirm" onClick={onConfirm} disabled={loading}>
            {loading ? 'Unenrolling...' : 'Yes, Unenroll'}
          </button>
        </div>
      </div>
    </div>
  );
}

export default function StudentCoursesListPage() {
  const [courses, setCourses] = useState([]);
  const [loading, setLoading] = useState(true);
  const [showJoinModal, setShowJoinModal] = useState(false);
  const [successMsg, setSuccessMsg] = useState('');
  const [courseToLeave, setCourseToLeave] = useState(null);
  const [leavingCourse, setLeavingCourse] = useState(false);
  const [leaveError, setLeaveError] = useState('');
  const [openCourseMenuId, setOpenCourseMenuId] = useState(null);

  const fetchCourses = () => {
    api.get('/courses')
      .then((res) => setCourses(res.data.courses || []))
      .catch(console.error)
      .finally(() => setLoading(false));
  };

  useEffect(() => { fetchCourses(); }, []);

  useEffect(() => {
    if (openCourseMenuId === null) return undefined;

    const closeMenu = () => setOpenCourseMenuId(null);
    const closeMenuOnEscape = (event) => {
      if (event.key === 'Escape') closeMenu();
    };

    document.addEventListener('click', closeMenu);
    document.addEventListener('keydown', closeMenuOnEscape);
    return () => {
      document.removeEventListener('click', closeMenu);
      document.removeEventListener('keydown', closeMenuOnEscape);
    };
  }, [openCourseMenuId]);

  const handleJoined = (message) => {
    setShowJoinModal(false);
    setSuccessMsg(message);
    fetchCourses();
    setTimeout(() => setSuccessMsg(''), 4000);
  };

  const openUnenrollModal = (course) => {
    setCourseToLeave(course);
    setLeaveError('');
  };

  const closeUnenrollModal = () => {
    if (leavingCourse) return;
    setCourseToLeave(null);
    setLeaveError('');
  };

  const handleUnenroll = async () => {
    if (!courseToLeave || leavingCourse) return;

    setLeavingCourse(true);
    setLeaveError('');
    try {
      const response = await api.post(`/courses/${courseToLeave.id}/leave`);
      setCourses((current) => current.filter((course) => course.id !== courseToLeave.id));
      setCourseToLeave(null);
      setSuccessMsg(response.data.message || 'You have unenrolled from the course.');
      setTimeout(() => setSuccessMsg(''), 4000);
    } catch (error) {
      setLeaveError(error.response?.data?.message || 'Could not unenroll from this course. Please try again.');
    } finally {
      setLeavingCourse(false);
    }
  };

  if (loading) {
    return <div className="loading-state">Loading courses...</div>;
  }

  return (
    <div className="dashboard-main">

      {/* Page heading */}
      <header className="dashboard-title-row">
        <h1>My Courses</h1>
        <button
          onClick={() => setShowJoinModal(true)}
          className="bg-indigo-600 text-white px-4 py-2 rounded-lg text-sm font-medium hover:bg-indigo-700 transition-colors"
        >
          + Join with Code
        </button>
      </header>

      {successMsg && (
        <div className="mb-4 p-3 bg-green-50 border border-green-200 rounded-lg text-sm text-green-700">
          {successMsg}
        </div>
      )}

      {showJoinModal && (
        <JoinByCodeModal onClose={() => setShowJoinModal(false)} onJoined={handleJoined} />
      )}

      {courseToLeave && (
        <UnenrollModal
          course={courseToLeave}
          loading={leavingCourse}
          error={leaveError}
          onCancel={closeUnenrollModal}
          onConfirm={handleUnenroll}
        />
      )}

      {/* Course cards — exact same markup as the original dashboard course list */}
      <div className="courses-list">
        {courses.length === 0 ? (
          <div className="empty-card">You are not enrolled in any courses yet.</div>
        ) : (
          courses.map((course, idx) => {
            const theme = courseColors[idx % courseColors.length];
            return (
              <div className="student-course-card-shell" key={course.id}>
                <Link to={`/student/courses/${course.id}`} className="course-card">
                <div className="course-card-left" style={{ background: theme.bg }}>
                  {theme.icon}
                </div>
                <div className="course-card-content">
                  <h2>{course.name}</h2>
                  <p>
                    {course.description ||
                      [course.code, course.year_level, course.section ? `Section ${course.section}` : 'Section N/A'].filter(Boolean).join(' · ')}
                  </p>
                  <small>
                    By <strong>
                      {course.instructor?.first_name} {course.instructor?.last_name}
                    </strong>
                  </small>
                </div>
                </Link>
                <div className="student-course-options" onClick={(event) => event.stopPropagation()}>
                  <button
                    type="button"
                    className="student-course-menu-trigger"
                    onClick={() => setOpenCourseMenuId((current) => current === course.id ? null : course.id)}
                    aria-label={`Course options for ${course.name}`}
                    aria-haspopup="menu"
                    aria-expanded={openCourseMenuId === course.id}
                  >
                    <MoreVertIcon sx={{ fontSize: 22 }} />
                  </button>
                  {openCourseMenuId === course.id && (
                    <div className="student-course-menu" role="menu">
                      <button
                        type="button"
                        role="menuitem"
                        className="student-course-menu-item student-course-menu-item--danger"
                        onClick={() => {
                          setOpenCourseMenuId(null);
                          openUnenrollModal(course);
                        }}
                      >
                        <LogoutIcon sx={{ fontSize: 17 }} />
                        <span>Unenroll</span>
                      </button>
                    </div>
                  )}
                </div>
              </div>
            );
          })
        )}
      </div>
    </div>
  );
}
