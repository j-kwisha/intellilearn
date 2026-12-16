const COLORS = { completion: '#16a085', assessment: '#5b6ee1' };

export default function ProgressLineChart({ data = [], completionLabel = 'Module completion', assessmentLabel = 'Assessment performance' }) {
  const width = 760, height = 280, left = 52, right = 20, top = 24, bottom = 56;
  const innerWidth = width - left - right, innerHeight = height - top - bottom;
  const x = (index) => left + (data.length <= 1 ? innerWidth / 2 : (index / (data.length - 1)) * innerWidth);
  const y = (value) => top + innerHeight - (Math.max(0, Math.min(100, Number(value) || 0)) / 100) * innerHeight;
  const points = (key) => data.map((item, index) => item[key] == null ? null : `${x(index)},${y(item[key])}`).filter(Boolean).join(' ');

  if (!data.length) return <div className="learning-chart-empty">No published modules are available yet.</div>;

  return (
    <div className="learning-chart-wrap">
      <div className="learning-chart-legend" aria-hidden="true">
        <span><i style={{ background: COLORS.completion }} />{completionLabel}</span>
        <span><i style={{ background: COLORS.assessment }} />{assessmentLabel}</span>
      </div>
      <svg className="learning-chart" viewBox={`0 0 ${width} ${height}`} role="img" aria-labelledby="learning-chart-title learning-chart-desc">
        <title id="learning-chart-title">Learning progress by module</title>
        <desc id="learning-chart-desc">Line graph comparing completion and assessment percentages from zero to one hundred for each module.</desc>
        {[0, 25, 50, 75, 100].map((tick) => (
          <g key={tick}>
            <line x1={left} x2={width - right} y1={y(tick)} y2={y(tick)} className="learning-chart-grid" />
            <text x={left - 10} y={y(tick) + 4} textAnchor="end" className="learning-chart-axis">{tick}%</text>
          </g>
        ))}
        {points('completion') && <polyline points={points('completion')} fill="none" stroke={COLORS.completion} strokeWidth="4" strokeLinecap="round" strokeLinejoin="round" />}
        {points('assessment') && <polyline points={points('assessment')} fill="none" stroke={COLORS.assessment} strokeWidth="4" strokeLinecap="round" strokeLinejoin="round" />}
        {data.map((item, index) => (
          <g key={`${item.label}-${index}`}>
            <text x={x(index)} y={height - 24} textAnchor="middle" className="learning-chart-axis">{item.label}</text>
            <circle cx={x(index)} cy={y(item.completion)} r="5" fill={COLORS.completion}><title>{item.title}: {completionLabel} {item.completion}%</title></circle>
            {item.assessment != null && <circle cx={x(index)} cy={y(item.assessment)} r="5" fill={COLORS.assessment}><title>{item.title}: {assessmentLabel} {item.assessment}%</title></circle>}
          </g>
        ))}
      </svg>
    </div>
  );
}
