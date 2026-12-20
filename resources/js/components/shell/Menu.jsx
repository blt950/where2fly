import { Link, usePage } from '@inertiajs/react';

import NavItem from './NavItem';
import { useMapLayout } from '../context/MapLayoutContext';
import { assetUrl } from '../host/host';

// The header; its links come from NavigationHelper (`nav`), shared with the bottom nav and footer.
// The compact layout hides them (shell.scss) and has the bottom nav instead
const Menu = () => {
    const { nav, isProduction } = usePage().props;
    const { registerHeader } = useMapLayout();
    const { main, feedback, account, login, community } = nav;
    const donate = community.find((item) => item.key === 'donate');
    const social = community.filter((item) => item.key !== 'donate');

    const navLink = (item, icon) => (
        <li className="nav-item" key={item.key}>
            <NavItem item={item} className={`nav-link${item.active ? ' active' : ''}`}>
                <i className={`fa-sharp ${icon ?? item.icon}`}></i>&nbsp; {item.label}
            </NavItem>
        </li>
    );

    return (
        <>
            <header className="mb-auto" ref={registerHeader}>
                <nav className="navbar navbar-expand navbar-dark">
                    <div className="d-flex d-row">
                        <Link href={main[0].href} className="d-block navbar-brand mb-0 logo">Where2Fly</Link>
                        <NavItem item={donate} className="donate btn btn-sm btn-light">
                            <img src={assetUrl('/img/kofi_symbol.svg')} alt="Coffee cup with a heart" />
                            {donate.label}
                        </NavItem>
                    </div>
                    <div className="navbar-collapse" id="navbarMenu">
                        <ul className="navbar-nav ms-auto">
                            {main.map((item) => navLink(item))}
                            {navLink(feedback, `${feedback.icon}${feedback.unread ? ' unread' : ''}`)}

                            {login && navLink(login)}
                            {account && (
                                <li className="nav-item dropdown">
                                    <a className={`nav-link dropdown-toggle${account.active ? ' active' : ''}`} href="#" id="navbarDropdown"
                                        role="button" data-bs-toggle="dropdown" aria-expanded="false">
                                        {account.notifications
                                            ? <i className="fa-sharp fa-bell text-warning"></i>
                                            : <i className="fa-sharp fa-user"></i>}
                                        &nbsp;{account.label}
                                    </a>
                                    <ul className="dropdown-menu" aria-labelledby="navbarDropdown">
                                        {account.items.map((item) => (
                                            <li key={item.key}>
                                                {item.key === 'logout' && <hr className="dropdown-divider" />}
                                                <NavItem item={item} className={`dropdown-item${item.active ? ' active' : ''}`}>
                                                    {item.label}
                                                    {item.key === 'admin' && account.notifications > 0 && (
                                                        <> <span className="badge bg-warning text-dark">{account.notifications}</span></>
                                                    )}
                                                </NavItem>
                                            </li>
                                        ))}
                                    </ul>
                                </li>
                            )}

                            {social.map((item) => (
                                <li className="nav-item" key={item.key}>
                                    <NavItem item={item} className="nav-link">
                                        <i className={item.icon}></i>
                                        <span className="visually-hidden">{item.label}</span>
                                    </NavItem>
                                </li>
                            ))}
                        </ul>
                    </div>
                </nav>
            </header>
            {!isProduction && <span className="testbadge badge bg-danger  ms-2 mt-2" role="alert">TEST</span>}
        </>
    );
};

export default Menu;
