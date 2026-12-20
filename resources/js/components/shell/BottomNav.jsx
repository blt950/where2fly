import { usePage } from '@inertiajs/react';

import NavItem from './NavItem';

// Community links left out of the menu, to keep it short
const LEFT_OUT = ['github', 'donate'];

// A yellow dot after the label; `detail` is what screen readers hear instead
const withDot = (label, detail) => <span className="unread-label">{label}<span className="visually-hidden"> ({detail})</span></span>;

// An empty one keeps the labels in line. Brand icons (external) bring their own style class.
const MenuIcon = ({ item }) => (
    <span className="menu-icon" aria-hidden="true">
        {item.icon && <i className={item.external ? item.icon : `fa-sharp ${item.icon}`}></i>}
    </span>
);

// The compact layout's navigation, from NavigationHelper (`nav`). `onNavigate` lets the shell bring a
// collapsed drawer back, even for the page already open; `onSearchOpened` opens it fully for the form
const BottomNav = ({ onNavigate, onSearchOpened }) => {
    const { main, feedback, account, login, community, info, moreActive, version } = usePage().props.nav;

    const menuItem = (item, label = item.label) => (
        <li key={item.key}>
            <NavItem item={item} className={`dropdown-item${item.active ? ' active' : ''}`} onClick={onNavigate}>
                <MenuIcon item={item} />{label}
            </NavItem>
        </li>
    );

    return (
        <nav className="bottom-nav" aria-label="Main">
            {main.map((item) => (
                <NavItem key={item.key} item={item} className="bottom-nav-tab" onClick={onNavigate}
                    {...(item.key === 'search' ? { onSuccess: onSearchOpened } : {})}>
                    <i className={`fa-sharp ${item.icon}`} aria-hidden="true"></i>
                    <span>{item.label}</span>
                </NavItem>
            ))}

            {/* Static display, not Popper: a transform-positioned menu over the drawer was composited
                as a black block across the map in Chromium */}
            <div className="dropup bottom-nav-more">
                <button type="button" className="bottom-nav-tab" data-bs-toggle="dropdown" data-bs-display="static"
                    aria-expanded="false" aria-current={moreActive ? 'page' : undefined}>
                    <i className={`fa-sharp ${account?.notifications || feedback.unread ? 'fa-bell text-warning' : 'fa-bars'}`} aria-hidden="true"></i>
                    <span>More</span>
                </button>
                <ul className="dropdown-menu dropdown-menu-end">
                    {community.filter((item) => !LEFT_OUT.includes(item.key)).map((item) => menuItem(item))}
                    <li><hr className="dropdown-divider" /></li>
                    {account && account.items.map((item) => menuItem(item, {
                        settings: `${item.label} (${account.label})`,
                        admin: account.notifications ? withDot(item.label, `${account.notifications} to review`) : item.label,
                    }[item.key] ?? item.label))}
                    {login && menuItem(login)}
                    <li><hr className="dropdown-divider" /></li>
                    {menuItem(feedback, feedback.unread ? withDot(feedback.label, 'new') : feedback.label)}
                    {info.map((item) => menuItem(item))}
                    <li><span className="dropdown-item-text text-white-50 small">{version}</span></li>
                </ul>
            </div>
        </nav>
    );
};

export default BottomNav;
