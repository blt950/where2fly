// `children` holds the page's actions, below the title.
const PageTitle = ({ title, subtitle, children }) => (
    <div className="title page-title">
        <h1>{title}</h1>
        {subtitle && <h2 className="mb-0">{subtitle}</h2>}
        {children}
    </div>
);

export default PageTitle;
